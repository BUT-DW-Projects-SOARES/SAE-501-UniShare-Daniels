<?php

namespace App\Tests\Functional\Notification;

use App\Security\User;
use App\Service\Notification\NotificationService;
use App\Service\Notification\PushConfiguration;
use App\Service\Notification\PushService;
use App\Service\Notification\PushTransport;
use App\Service\Notification\PushValidator;
use App\Service\Notification\PushWorker;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\Connection;
use Minishlink\WebPush\VAPID;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PushTest extends WebTestCase
{
    private Connection $db;
    private array $ids = [];

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            foreach ($this->ids as $id) {
                $this->db->delete('utilisateur', ['id' => $id]);
            }
        }
        parent::tearDown();
    }

    public function testSessionCsrfSeparatePreferencesDeduplicationAndDisable(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $owner = $this->account();
        $other = $this->account();
        $client->loginUser($owner);
        $page = $client->request('GET', '/compte');
        $token = $page->filter('[data-web-push]')->attr('data-push-csrf');
        $data = [
            '_csrf_token' => $token,
            'subscription' => json_encode($this->subscription()),
            'user_id' => $other->getId(),
        ];
        $client->request('POST', '/compte/push/activer', array_replace($data, ['_csrf_token' => 'invalid']));
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->rowCount('push_subscription'));
        $client->request('POST', '/compte/push/activer', $data);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->rowCount('push_subscription'));
        self::assertSame(1, (int) $this->preference($owner));
        self::assertSame(0, (int) $this->preference($other));
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT notifications_email FROM utilisateur WHERE id = ?', [$owner->getId()]),
        );
        $client->request('POST', '/compte/push/activer', $data);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->rowCount('push_subscription'));
        $client->loginUser($other);
        $otherPage = $client->request('GET', '/compte');
        $otherToken = $otherPage->filter('[data-web-push]')->attr('data-push-csrf');
        $client->request('POST', '/compte/push/activer', array_replace($data, ['_csrf_token' => $otherToken]));
        self::assertResponseStatusCodeSame(422);
        $client->request('POST', '/compte/push/desactiver', ['_csrf_token' => $otherToken]);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->rowCount('push_subscription'));
        $client->loginUser($owner);
        $page = $client->request('GET', '/compte');
        $client->request('POST', '/compte/push/desactiver', [
            '_csrf_token' => $page->filter('[data-web-push]')->attr('data-push-csrf'),
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->rowCount('push_subscription'));
        self::assertSame(0, (int) $this->preference($owner));
    }

    public function testAtomicPublicationRollbackAndBoundedRetriesWithoutNetwork(): void
    {
        self::createClient();
        $owner = $this->account();
        $push = self::getContainer()->get(PushService::class);
        $push->subscribe($owner->getId(), $this->subscription());
        $notifications = self::getContainer()->get(NotificationService::class);
        $this->db->beginTransaction();
        $notifications->publish($owner->getId(), 'reservation', 'Private business message');
        self::assertSame(1, $this->rowCount('push_outbox'));
        $this->db->rollBack();
        self::getContainer()->get(OrmStore::class)->manager()->clear();
        self::assertSame(0, $this->rowCount('push_outbox'));
        self::assertSame(0, $this->rowCount('notification'));
        $notifications->publish($owner->getId(), 'reservation', 'Private business message');
        $transport = $this->createMock(PushTransport::class);
        $transport->expects(self::exactly(5))->method('send')->willReturn(503);
        $worker = new PushWorker(self::getContainer()->get(OrmStore::class), $transport);
        for ($i = 0; $i < 5; $i++) {
            $this->db->executeStatement("UPDATE push_outbox SET disponible_le = '2020-01-01'");
            self::assertSame(1, $worker->run());
            if ($i < 4) {
                self::assertSame(0, $worker->run());
            }
        }
        self::assertSame(0, $this->rowCount('push_outbox'));
        self::assertSame(1, $this->rowCount('notification'));
        self::assertStringNotContainsString('Private', self::getContainer()->get(PushConfiguration::class)->payload());
    }

    public function testSuccessExpiredPermanentDisabledAndSuspendedDeliveries(): void
    {
        self::createClient();
        $owner = $this->account();
        $push = self::getContainer()->get(PushService::class);
        $orm = self::getContainer()->get(OrmStore::class);
        foreach ([201, 400, 404, 410] as $status) {
            $push->subscribe($owner->getId(), $this->subscription());
            self::getContainer()->get(NotificationService::class)->publish($owner->getId(), 'test', 'Private');
            $transport = $this->createMock(PushTransport::class);
            $transport->expects(self::once())->method('send')->willReturn($status);
            self::assertGreaterThanOrEqual(1, (new PushWorker($orm, $transport))->run());
            self::assertSame(0, $this->rowCount('push_outbox'));
            if (in_array($status, [404, 410])) {
                self::assertSame(0, $this->rowCount('push_subscription'));
            }
            $push->disable($owner->getId());
        }
        foreach (
            ['notifications_push' => 0, 'suspendu_le' => gmdate('Y-m-d H:i:s'), 'anonymise_le' => gmdate('Y-m-d H:i:s')]
            as $field => $value
        ) {
            $this->db->update(
                'utilisateur',
                ['notifications_push' => 0, 'suspendu_le' => null, 'anonymise_le' => null],
                ['id' => $owner->getId()],
            );
            $push->subscribe($owner->getId(), $this->subscription());
            self::getContainer()->get(NotificationService::class)->publish($owner->getId(), 'test', 'Private');
            $this->db->update('utilisateur', [$field => $value], ['id' => $owner->getId()]);
            $transport = $this->createMock(PushTransport::class);
            $transport->expects(self::never())->method('send');
            self::assertSame(0, (new PushWorker($orm, $transport))->run());
            self::assertSame(0, $this->rowCount('push_subscription'));
            self::assertSame(0, $this->rowCount('push_outbox'));
        }
    }

    public function testInvalidEndpointsAndKeysRejectBeforeMutationAndDeviceLimit(): void
    {
        self::createClient();
        $owner = $this->account();
        $push = self::getContainer()->get(PushService::class);
        $input = $this->subscription();
        foreach (
            [
                'https://127.0.0.1/push',
                'https://fcm.googleapis.com.evil.invalid/push',
                'http://fcm.googleapis.com/push',
                'https://fcm.googleapis.com:443/push',
                'https://user@fcm.googleapis.com/push',
                'https://fcm.googleapis.com/push#fragment',
            ]
            as $endpoint
        ) {
            try {
                $push->subscribe($owner->getId(), array_replace($input, ['endpoint' => $endpoint]));
                self::fail('Invalid endpoint accepted');
            } catch (\DomainException) {
                self::assertSame(0, $this->rowCount('push_subscription'));
            }
        }
        foreach (['p256dh' => 'invalid', 'auth' => 'AA=='] as $key => $value) {
            try {
                $push->subscribe(
                    $owner->getId(),
                    array_replace($input, ['keys' => array_replace($input['keys'], [$key => $value])]),
                );
                self::fail('Invalid key accepted');
            } catch (\DomainException) {
                self::assertSame(0, $this->rowCount('push_subscription'));
            }
        }
        for ($i = 0; $i < 5; $i++) {
            $push->subscribe($owner->getId(), $this->subscription());
        }
        self::assertSame(5, $this->rowCount('push_subscription'));
        $this->expectException(\DomainException::class);
        $push->subscribe($owner->getId(), $this->subscription());
    }

    public function testLogoutRemovesOnlyThisSessionSubscriptionAndKeepsOtherDevicesAndPreference(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $owner = $this->account();
        $client->loginUser($owner);
        $push = self::getContainer()->get(PushService::class);
        $push->subscribe($owner->getId(), $this->subscription());
        $page = $client->request('GET', '/compte');
        $client->request('POST', '/compte/push/activer', [
            '_csrf_token' => $page->filter('[data-web-push]')->attr('data-push-csrf'),
            'subscription' => json_encode($this->subscription()),
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->rowCount('push_subscription'));
        $page = $client->request('GET', '/compte');
        $form = $page->filter('form[action*="deconnexion"]')->first()->form();
        $client->submit($form);
        self::assertResponseRedirects();
        self::assertSame(1, $this->rowCount('push_subscription'));
        self::assertSame(1, (int) $this->preference($owner));
    }

    private function subscription(): array
    {
        return [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/' . bin2hex(random_bytes(12)),
            'keys' => [
                'p256dh' => VAPID::createVapidKeys()['publicKey'],
                'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            ],
        ];
    }

    private function preference(User $user): mixed
    {
        return $this->db->fetchOne('SELECT notifications_push FROM utilisateur WHERE id = ?', [$user->getId()]);
    }

    private function rowCount(string $table): int
    {
        $params = $this->ids;
        $placeholders = implode(',', array_fill(0, count($params), '?'));
        $sql =
            $table === 'push_outbox'
                ? 'SELECT COUNT(*) FROM push_outbox o JOIN push_subscription s ON s.id = o.subscription_id WHERE s.utilisateur_id IN (' .
                    $placeholders .
                    ')'
                : 'SELECT COUNT(*) FROM ' . $table . ' WHERE utilisateur_id IN (' . $placeholders . ')';
        return (int) $this->db->fetchOne($sql, $params);
    }

    private function account(): User
    {
        $this->db = self::getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $this->db->fetchOne('SELECT DATABASE()'));
        $email = bin2hex(random_bytes(8)) . '@example.invalid';
        $now = gmdate('Y-m-d H:i:s');
        $this->db->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Test',
            'nom' => 'Push',
            'mot_de_passe_hash' => 'unused',
            'role' => 'ROLE_ENSEIGNANT',
            'notifications_email' => 0,
            'email_verifie_le' => $now,
            'approuve_le' => $now,
            'cree_le' => $now,
        ]);
        $this->ids[] = $id = (int) $this->db->lastInsertId();
        return new User($id, $email, 'Test Push', 'ROLE_ENSEIGNANT', 'unused');
    }
}

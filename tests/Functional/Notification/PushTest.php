<?php

namespace App\Tests\Functional\Notification;

use App\Security\User;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Symfony\Component\Console\Tester\CommandTester;
use App\Command\PushSendCommand;
use RuntimeException;
use Throwable;
use LogicException;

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

    public function testNotificationSettingsKeepChannelsIndependentAndDisableAllForOnlyTheOwner(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $owner = $this->account();
        $other = $this->account();
        $push = self::getContainer()->get(PushService::class);
        $ownerSubscription = $this->subscription();
        $push->subscribe($owner->getId(), $ownerSubscription);
        $otherSubscription = $this->subscription();
        $otherSubscription['endpoint'] .= '/other';
        $push->subscribe($other->getId(), $otherSubscription);
        $notifications = self::getContainer()->get(NotificationService::class);
        $notifications->publish($owner->getId(), 'reservation', 'Historique conservé');
        $notifications->publish($other->getId(), 'reservation', 'Autre compte');
        $client->loginUser($owner);
        $page = $client->request('GET', '/compte');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-web-push]'));
        $panel = $page->filter('[data-web-push]');
        self::assertSame(
            self::getContainer()->get(PushConfiguration::class)->publicKey(),
            $panel->attr('data-push-key'),
        );
        self::assertNotSame('', $panel->attr('data-push-key'));
        self::assertSame('/compte/push/activer', $panel->attr('data-push-enable-url'));
        self::assertSame('/compte/push/desactiver', $panel->attr('data-push-disable-url'));
        $client->request('POST', $panel->attr('data-push-enable-url'), [
            '_csrf_token' => $panel->attr('data-push-csrf'),
            'subscription' => json_encode($ownerSubscription),
        ]);
        self::assertResponseIsSuccessful();
        $form = $page->filter('form[action="/notifications/preferences"]')->form();
        $client->request('POST', '/notifications/preferences', ['_csrf_token' => 'invalid', 'action' => 'disable_all']);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($notifications->preferences($owner->getId())['notifications_site']);
        $client->submit($form, ['notifications_site' => false, 'notifications_email' => '1']);
        self::assertResponseRedirects('/compte', 303);
        self::assertSame(
            [
                'notifications_site' => false,
                'notifications_email' => true,
                'notifications_push' => true,
            ],
            $notifications->preferences($owner->getId()),
        );
        $notifications->publish($owner->getId(), 'reservation', 'Push sans cloche');
        self::assertCount(1, $notifications->listForUser($owner->getId()));
        self::assertSame(1, $notifications->countUnread($owner->getId()));
        self::assertSame(3, $this->rowCount('push_outbox'));
        $list = $client->request('GET', '/notifications');
        self::assertCount(0, $list->filter('[data-web-push]'));
        self::assertCount(1, $list->filter('a[href="/compte#notification-settings"]'));
        self::assertStringNotContainsString('Push sans cloche', $client->getResponse()->getContent());
        $page = $client->request('GET', '/compte');
        $client->request(
            'POST',
            '/notifications/preferences',
            $page->selectButton('Ne recevoir aucune notification')->form()->getPhpValues() + [
                'user_id' => $other->getId(),
            ],
        );
        self::assertResponseRedirects('/compte', 303);
        self::assertSame(
            [
                'notifications_site' => false,
                'notifications_email' => false,
                'notifications_push' => false,
            ],
            $notifications->preferences($owner->getId()),
        );
        self::assertSame(1, $this->rowCount('push_subscription'));
        self::assertSame(1, $this->rowCount('push_outbox'));
        self::assertTrue($notifications->preferences($other->getId())['notifications_site']);
        self::assertTrue($notifications->preferences($other->getId())['notifications_push']);
        $notifications->publish($owner->getId(), 'trajet_annule', 'Aucune nouvelle alerte');
        self::assertCount(1, $notifications->listForUser($owner->getId()));
        self::assertSame(1, $this->rowCount('push_outbox'));
        $page = $client->followRedirect();
        $client->submit($page->selectButton('Enregistrer mes préférences')->form(), ['notifications_site' => '1']);
        self::assertResponseRedirects('/compte', 303);
        $notifications->publish($owner->getId(), 'reservation', 'Réception rétablie');
        self::assertCount(2, $notifications->listForUser($owner->getId()));
        self::assertFalse($notifications->preferences($owner->getId())['notifications_push']);
        self::assertSame(1, $this->rowCount('push_outbox'));
    }

    public function testAccountUsesTheSameSettingsAndReturnsToTheAccount(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $owner = $this->account();
        $client->loginUser($owner);
        $page = $client->request('GET', '/compte');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-push-toggle]'));
        $form = $page->filter('form[action="/notifications/preferences"]')->form();
        self::assertSame('account', $form->get('return_to')->getValue());
        $client->submit($form, ['notifications_site' => false, 'notifications_email' => '1']);
        self::assertResponseRedirects('/compte', 303);
        self::assertSame(
            [
                'notifications_site' => false,
                'notifications_email' => true,
                'notifications_push' => false,
            ],
            self::getContainer()->get(NotificationService::class)->preferences($owner->getId()),
        );
    }

    public function testPublicationUsesCurrentChannelPreferencesInsteadOfAnOlderTransactionSnapshot(): void
    {
        self::createClient();
        $owner = $this->account();
        $otherConnection = DriverManager::getConnection($this->db->getParams());
        try {
            $this->db->beginTransaction();
            self::assertSame(
                1,
                (int) $this->db->fetchOne('SELECT notifications_site FROM utilisateur WHERE id = ?', [$owner->getId()]),
            );
            $otherConnection->transactional(function (Connection $db) use ($owner): void {
                $db->update(
                    'utilisateur',
                    ['notifications_site' => 0, 'notifications_push' => 1],
                    ['id' => $owner->getId()],
                );
                $db->insert(
                    'push_subscription',
                    PushValidator::validate($this->subscription()) + [
                        'utilisateur_id' => $owner->getId(),
                        'cree_le' => gmdate('Y-m-d H:i:s'),
                    ],
                );
            });
            self::getContainer()
                ->get(NotificationService::class)
                ->publish($owner->getId(), 'reservation', 'Current preference');
            $this->db->commit();
            self::assertSame(0, self::getContainer()->get(NotificationService::class)->countUnread($owner->getId()));
            self::assertSame(1, $this->rowCount('push_outbox'));
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            $otherConnection->close();
        }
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
            $worker = new PushWorker($orm, $transport);
            self::assertGreaterThanOrEqual(1, $worker->run());
            self::assertSame(
                [
                    'sent' => (int) ($status === 201),
                    'retried' => 0,
                    'rejected' => (int) ($status === 400),
                    'expired' => (int) in_array($status, [404, 410], true),
                ],
                $worker->statistics(),
            );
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

    public function testStatusRejectsAStaleDeviceAndRecognizesAnOwnedSubscription(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $owner = $this->account();
        $other = $this->account();
        $push = self::getContainer()->get(PushService::class);
        $stale = $this->subscription();
        $active = $this->subscription();
        $foreign = $this->subscription();
        $push->subscribe($owner->getId(), $stale);
        $push->disable($owner->getId());
        $push->subscribe($owner->getId(), $active);
        $push->subscribe($other->getId(), $foreign);
        $client->loginUser($owner);
        $page = $client->request('GET', '/compte');
        $panel = $page->filter('[data-web-push]');
        $url = $panel->attr('data-push-status-url');
        self::assertSame('/compte/push/etat', $url);

        foreach ([[$stale, false], [$foreign, false], [$active, true]] as [$subscription, $expected]) {
            $client->request('POST', $url, [
                '_csrf_token' => $panel->attr('data-push-csrf'),
                'subscription' => json_encode(['endpoint' => $subscription['endpoint']]),
            ]);
            self::assertResponseIsSuccessful();
            self::assertSame(['registered' => $expected], json_decode($client->getResponse()->getContent(), true));
        }
        self::assertSame(2, $this->rowCount('push_subscription'));
    }

    public function testLogoutInvalidatesTheSessionWhenSubscriptionCleanupTimesOut(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $owner = $this->account();
        $client->loginUser($owner);
        $page = $client->request('GET', '/compte');
        $client->request('POST', '/compte/push/activer', [
            '_csrf_token' => $page->filter('[data-web-push]')->attr('data-push-csrf'),
            'subscription' => json_encode($this->subscription()),
        ]);
        self::assertResponseIsSuccessful();
        $page = $client->request('GET', '/compte');
        $form = $page->filter('form[action*="deconnexion"]')->first()->form();
        $locker = DriverManager::getConnection($this->db->getParams());
        $original = (int) $this->db->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        try {
            self::assertStringEndsWith('_test', (string) $locker->fetchOne('SELECT DATABASE()'));
            $locker->beginTransaction();
            self::assertNotFalse(
                $locker->fetchOne('SELECT id FROM push_subscription WHERE utilisateur_id = ? FOR UPDATE', [
                    $owner->getId(),
                ]),
            );
            $this->db->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
            $client->submit($form);
            self::assertResponseRedirects();
            $client->request('GET', '/compte');
            self::assertResponseRedirects('/connexion');
        } finally {
            $locker->close();
            $this->db->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . $original);
        }
    }

    public function testRealTransportSignsAndEncryptsWithoutContactingProvider(): void
    {
        self::createClient();
        $history = [];
        $handler = \GuzzleHttp\HandlerStack::create(
            new \GuzzleHttp\Handler\MockHandler([
                new \GuzzleHttp\Psr7\Response(201),
                new \GuzzleHttp\Psr7\Response(410),
                new \GuzzleHttp\Psr7\Response(503),
            ]),
        );
        $handler->push(\GuzzleHttp\Middleware::history($history));
        $transport = new PushTransport(self::getContainer()->get(PushConfiguration::class), ['handler' => $handler]);
        $receiver = VAPID::createVapidKeys();
        $subscription = $this->subscription();
        $subscription['keys']['p256dh'] = $receiver['publicKey'];
        $input = ['endpoint' => $subscription['endpoint']] +
            $subscription['keys'] + [
                'notification_id' => 51,
                'type' => 'reservation',
                'contenu' => 'Camille Martin a rejoint le trajet aller du 2026-12-03 à 08:15.',
            ];
        foreach ([201, 410, 503] as $status) {
            self::assertSame($status, $transport->send($input));
        }
        self::assertCount(3, $history);
        foreach ($history as $exchange) {
            $request = $exchange['request'];
            self::assertSame('POST', $request->getMethod());
            self::assertSame($input['endpoint'], (string) $request->getUri());
            self::assertStringStartsWith('vapid t=', $request->getHeaderLine('Authorization'));
            self::assertSame('aes128gcm', $request->getHeaderLine('Content-Encoding'));
            self::assertSame('300', $request->getHeaderLine('TTL'));
            self::assertStringNotContainsString('Une nouvelle notification', (string) $request->getBody());
            self::assertGreaterThan(100, strlen((string) $request->getBody()));
            $payload = $this->decrypt((string) $request->getBody(), $receiver, $subscription['keys']['auth']);
            self::assertSame(51, $payload['id']);
            self::assertSame('Réservation de covoiturage', $payload['title']);
            self::assertSame($input['contenu'], $payload['body']);
            self::assertStringEndsWith('/notifications', $payload['url']);
            self::assertSame(['id', 'title', 'body', 'url'], array_keys($payload));
            self::assertFalse($exchange['options']['allow_redirects']);
            self::assertSame(3, $exchange['options']['connect_timeout']);
            self::assertSame(5, $exchange['options']['timeout']);
        }
    }

    public function testEnqueueLocksOnlyRecipientDevicesAndSurvivesAlreadyDeletedSubscription(): void
    {
        self::createClient();
        $owner = $this->account();
        $other = $this->account();
        $push = self::getContainer()->get(PushService::class);
        $orm = self::getContainer()->get(OrmStore::class);
        foreach ([$owner, $owner, $other] as $user) {
            $push->subscribe($user->getId(), $this->subscription());
        }
        $second = DriverManager::getConnection($this->db->getParams());
        $second->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $notifications = self::getContainer()->get(NotificationService::class);
        $this->db->beginTransaction();
        try {
            $notifications->publish(
                $owner->getId(),
                'reservation',
                'Camille a rejoint le trajet aller du 2026-12-03 à 08:15.',
            );
            self::assertSame(2, $this->rowCount('push_outbox'));
            $otherSubscription = (int) $this->db->fetchOne(
                'SELECT id FROM push_subscription WHERE utilisateur_id = ?',
                [$other->getId()],
            );
            self::assertSame(1, $second->delete('push_subscription', ['id' => $otherSubscription]));
            $ownSubscription = (int) $this->db->fetchOne(
                'SELECT MIN(id) FROM push_subscription WHERE utilisateur_id = ?',
                [$owner->getId()],
            );
            try {
                $second->delete('push_subscription', ['id' => $ownSubscription]);
                self::fail('A concurrent deletion must wait for publication commit');
            } catch (LockWaitTimeoutException) {
                self::assertSame(2, $this->rowCount('push_outbox'));
            }
            $this->db->commit();
            self::assertSame(1, $second->delete('push_subscription', ['id' => $ownSubscription]));
            self::assertSame(1, $this->rowCount('push_outbox'));
            $this->db->beginTransaction();
            $orm->rows('push_subscription', ['utilisateur_id' => $owner->getId()]);
            $second->delete('push_subscription', ['utilisateur_id' => $owner->getId()]);
            $notifications->publish(
                $owner->getId(),
                'reservation_annulee',
                'Camille a quitté le trajet retour du 2026-12-03 à 17:15.',
            );
            $this->db->commit();
            self::assertSame(0, $this->rowCount('push_outbox'));
            self::assertSame(2, $this->rowCount('notification'));
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            $orm->manager()->clear();
            $second->close();
        }
    }

    public function testTemporaryStatusesAndExceptionsRetryThenSucceedWithAggregateDiagnostics(): void
    {
        self::createClient();
        $owner = $this->account();
        self::getContainer()->get(PushService::class)->subscribe($owner->getId(), $this->subscription());
        $orm = self::getContainer()->get(OrmStore::class);
        foreach ([408, 425, 429, new RuntimeException('Sensitive provider diagnostic')] as $failure) {
            self::getContainer()
                ->get(NotificationService::class)
                ->publish($owner->getId(), 'reservation', 'Camille a rejoint le trajet aller du 2026-12-03 à 08:15.');
            $attempts = 0;
            $transport = $this->createMock(PushTransport::class);
            $transport
                ->expects(self::exactly(2))
                ->method('send')
                ->willReturnCallback(static function (array $row) use (&$attempts, $failure): int {
                    self::assertSame('reservation', $row['type']);
                    self::assertStringContainsString('08:15', $row['contenu']);
                    self::assertGreaterThan(0, (int) $row['notification_id']);
                    if ($attempts++ === 0) {
                        if ($failure instanceof Throwable) {
                            throw $failure;
                        }
                        return $failure;
                    }
                    return 201;
                });
            $worker = new PushWorker($orm, $transport);
            self::assertSame(1, $worker->run());
            self::assertSame(['sent' => 0, 'retried' => 1, 'rejected' => 0, 'expired' => 0], $worker->statistics());
            self::assertSame(0, $worker->run());
            $this->db->executeStatement("UPDATE push_outbox SET disponible_le = '2020-01-01'");
            $command = new CommandTester(new PushSendCommand($worker));
            self::assertSame(0, $command->execute([]));
            self::assertStringContainsString('envoyés=1 reprises=0 rejets=0 expirés=0', $command->getDisplay());
            self::assertStringNotContainsString('Sensitive', $command->getDisplay());
            self::assertStringNotContainsString('Camille', $command->getDisplay());
            self::assertSame(0, $this->rowCount('push_outbox'));
        }
    }

    public function testMonotoneBudgetReservesNetworkTimeoutAndNetworkRequiresCommit(): void
    {
        self::createClient();
        $owner = $this->account();
        self::getContainer()->get(PushService::class)->subscribe($owner->getId(), $this->subscription());
        $notifications = self::getContainer()->get(NotificationService::class);
        $notifications->publish($owner->getId(), 'reservation', 'First message');
        $notifications->publish($owner->getId(), 'reservation_annulee', 'Second message');
        $time = 100.0;
        $transport = $this->createMock(PushTransport::class);
        $transport
            ->expects(self::once())
            ->method('send')
            ->willReturnCallback(static function () use (&$time): int {
                $time = 140.0;
                return 201;
            });
        $worker = new PushWorker(self::getContainer()->get(OrmStore::class), $transport, static function () use (
            &$time,
        ): float {
            return $time;
        });
        $this->db->beginTransaction();
        try {
            $worker->run();
            self::fail('No network is allowed before commit');
        } catch (LogicException) {
            self::assertSame(2, $this->rowCount('push_outbox'));
        } finally {
            $this->db->rollBack();
        }
        self::assertSame(1, $worker->run());
        self::assertSame(1, $this->rowCount('push_outbox'));
        self::assertSame(1, $worker->statistics()['sent']);
    }

    public function testEventPayloadsUseOnlyNotificationFieldsAndHaveDistinctTitles(): void
    {
        self::createClient();
        $configuration = self::getContainer()->get(PushConfiguration::class);
        $first = json_decode(
            $configuration->payload([
                'notification_id' => 51,
                'type' => 'reservation',
                'contenu' => 'Camille a rejoint le trajet aller du 2026-12-03 à 08:15.',
                'ade' => 'private-token',
                'gps' => '48.12,7.34',
            ]),
            true,
        );
        $second = json_decode(
            $configuration->payload([
                'notification_id' => 52,
                'type' => 'trajet_annule',
                'contenu' => 'Alex a annulé le trajet retour du 2026-12-03 à 17:15.',
            ]),
            true,
        );
        self::assertNotSame($first['title'], $second['title']);
        self::assertNotSame($first['body'], $second['body']);
        self::assertSame(51, $first['id']);
        self::assertStringNotContainsString('private-token', json_encode($first));
        self::assertStringNotContainsString('48.12', json_encode($first));
    }

    public function testWorkerEncryptsDistinctBusinessNotificationsEndToEnd(): void
    {
        self::createClient();
        $owner = $this->account();
        $receiver = VAPID::createVapidKeys();
        $subscription = $this->subscription();
        $subscription['keys']['p256dh'] = $receiver['publicKey'];
        self::getContainer()->get(PushService::class)->subscribe($owner->getId(), $subscription);
        $notifications = self::getContainer()->get(NotificationService::class);
        $first = 'Camille Martin a rejoint le trajet aller du 2026-12-03 à 08:15.';
        $second = 'Alex Martin a annulé le trajet retour du 2026-12-03 à 17:15.';
        $notifications->publish($owner->getId(), 'reservation', $first);
        $notifications->publish($owner->getId(), 'trajet_annule', $second);
        $history = [];
        $handler = \GuzzleHttp\HandlerStack::create(
            new \GuzzleHttp\Handler\MockHandler([
                new \GuzzleHttp\Psr7\Response(201),
                new \GuzzleHttp\Psr7\Response(201),
            ]),
        );
        $handler->push(\GuzzleHttp\Middleware::history($history));
        $transport = new PushTransport(self::getContainer()->get(PushConfiguration::class), ['handler' => $handler]);
        $worker = new PushWorker(self::getContainer()->get(OrmStore::class), $transport);
        self::assertSame(2, $worker->run());
        self::assertCount(2, $history);
        $one = $this->decrypt((string) $history[0]['request']->getBody(), $receiver, $subscription['keys']['auth']);
        $two = $this->decrypt((string) $history[1]['request']->getBody(), $receiver, $subscription['keys']['auth']);
        self::assertSame($first, $one['body']);
        self::assertSame($second, $two['body']);
        self::assertNotSame($one['id'], $two['id']);
        self::assertNotSame($one['title'], $two['title']);
        self::assertSame(['sent' => 2, 'retried' => 0, 'rejected' => 0, 'expired' => 0], $worker->statistics());
    }

    public function testDriverCancellationNamesTheActorAcrossIndependentChannelsAndIsIdempotent(): void
    {
        self::createClient();
        $driver = $this->account();
        $passenger = $this->account();
        $services = self::getContainer();
        $this->db->update('utilisateur', ['prenom' => 'Camille', 'nom' => 'Martin'], ['id' => $driver->getId()]);
        $receiver = VAPID::createVapidKeys();
        $subscription = $this->subscription();
        $subscription['keys']['p256dh'] = $receiver['publicKey'];
        $services->get(PushService::class)->subscribe($passenger->getId(), $subscription);
        $observer = DriverManager::getConnection($this->db->getParams());
        self::assertStringEndsWith('_test', (string) $observer->fetchOne('SELECT DATABASE()'));
        $transport = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $messages = [];
        $trip = 0;
        $transport
            ->expects(self::exactly(4))
            ->method('send')
            ->willReturnCallback(function (\Symfony\Component\Mime\Email $mail) use (
                &$messages,
                &$trip,
                $observer,
                $passenger,
            ): void {
                self::assertFalse($this->db->isTransactionActive());
                self::assertSame('annule', $observer->fetchOne('SELECT statut FROM trajet WHERE id = ?', [$trip]));
                self::assertSame($passenger->getUserIdentifier(), $mail->getTo()[0]->getAddress());
                $messages[] = $mail->getTextBody();
            });
        $mailer = new \App\Service\Notification\UniShareMailer(
            $transport,
            new \Psr\Log\NullLogger(),
            $services->get('router'),
            $services->get('twig'),
            'sender@example.invalid',
            'null://null',
            'https://example.invalid',
            'test',
        );
        $orm = $services->get(OrmStore::class);
        $rides = new \App\Service\Covoiturage\RideService($orm, $services->get(NotificationService::class));
        $mailQueue = new \App\Service\Notification\RideMailQueue($orm, $mailer);
        $date = (new \DateTimeImmutable('tomorrow', new \DateTimeZone('Europe/Paris')))->format('Y-m-d');
        try {
            for ($channels = 0; $channels < 8; ++$channels) {
                $preferences = [
                    'notifications_site' => (bool) ($channels & 1),
                    'notifications_email' => (bool) ($channels & 2),
                    'notifications_push' => (bool) ($channels & 4),
                ];
                $this->db->update('utilisateur', array_map('intval', $preferences), ['id' => $passenger->getId()]);
                $direction = $channels % 2 ? 'aller' : 'retour';
                $this->db->insert('trajet', [
                    'conducteur_id' => $driver->getId(),
                    'date_locale' => $date,
                    'sens' => $direction,
                    'heure_depart' => '17:15:00',
                    'capacite' => 1,
                    'statut' => 'ouvert',
                ]);
                $trip = (int) $this->db->lastInsertId();
                $this->db->insert('reservation', [
                    'trajet_id' => $trip,
                    'passager_id' => $passenger->getId(),
                    'statut' => 'active',
                    'reserve_le' => gmdate('Y-m-d H:i:s'),
                ]);
                $count = $this->rowCount('notification');
                $outbox = $this->rowCount('push_outbox');
                $mailCount = count($messages);
                self::assertTrue($rides->cancel($driver->getId(), $trip));
                $expected = sprintf('Camille Martin a annulé le trajet %s du %s à 17:15.', $direction, $date);
                $notification = $this->db->fetchAssociative(
                    'SELECT * FROM notification WHERE utilisateur_id = ? ORDER BY id DESC LIMIT 1',
                    [$passenger->getId()],
                );
                self::assertSame($expected, $notification['contenu']);
                self::assertSame($driver->getId(), (int) $notification['acteur_id']);
                self::assertSame($preferences['notifications_site'], $notification['masquee_le'] === null);
                self::assertSame(
                    $preferences,
                    $services->get(NotificationService::class)->preferences($passenger->getId()),
                );
                self::assertSame($count + 2, $this->rowCount('notification'));
                self::assertSame($outbox + (int) $preferences['notifications_push'], $this->rowCount('push_outbox'));
                self::assertCount($mailCount, $messages);
                self::assertSame((int) $preferences['notifications_email'], $mailQueue->run()['sent']);
                self::assertCount($mailCount + (int) $preferences['notifications_email'], $messages);
                if ($preferences['notifications_email']) {
                    self::assertStringContainsString($expected, $messages[array_key_last($messages)]);
                }
                self::assertFalse($rides->cancel($driver->getId(), $trip));
                self::assertSame($count + 2, $this->rowCount('notification'));
                self::assertSame($outbox + (int) $preferences['notifications_push'], $this->rowCount('push_outbox'));
                self::assertSame(0, $mailQueue->run()['sent']);
                self::assertCount($mailCount + (int) $preferences['notifications_email'], $messages);
                if ($preferences['notifications_push']) {
                    $history = [];
                    $handler = \GuzzleHttp\HandlerStack::create(
                        new \GuzzleHttp\Handler\MockHandler([new \GuzzleHttp\Psr7\Response(201)]),
                    );
                    $handler->push(\GuzzleHttp\Middleware::history($history));
                    $worker = new PushWorker(
                        $services->get(OrmStore::class),
                        new PushTransport($services->get(PushConfiguration::class), ['handler' => $handler]),
                    );
                    self::assertSame(1, $worker->run());
                    self::assertCount(1, $history);
                    $payload = $this->decrypt(
                        (string) $history[0]['request']->getBody(),
                        $receiver,
                        $subscription['keys']['auth'],
                    );
                    self::assertSame($expected, $payload['body']);
                    self::assertSame((int) $notification['id'], $payload['id']);
                }
            }
        } finally {
            $observer->close();
            $this->db->executeStatement(
                'DELETE r FROM reservation r JOIN trajet t ON t.id = r.trajet_id WHERE t.conducteur_id = ?',
                [$driver->getId()],
            );
            $this->db->delete('trajet', ['conducteur_id' => $driver->getId()]);
        }
    }

    private function decrypt(string $body, array $receiver, string $authentication): array
    {
        $decode = static fn(string $value): string => base64_decode(strtr($value, '-_', '+/'));
        $public = substr($body, 21, ord($body[20]));
        $pem =
            "-----BEGIN PUBLIC KEY-----\n" .
            chunk_split(
                base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $public),
                64,
                "\n",
            ) .
            "-----END PUBLIC KEY-----\n";
        $privatePem =
            "-----BEGIN EC PRIVATE KEY-----\n" .
            chunk_split(
                base64_encode(
                    hex2bin('30310201010420') . $decode($receiver['privateKey']) . hex2bin('a00a06082a8648ce3d030107'),
                ),
                64,
                "\n",
            ) .
            "-----END EC PRIVATE KEY-----\n";
        $secret = openssl_pkey_derive(openssl_pkey_get_public($pem), openssl_pkey_get_private($privatePem), 32);
        $ikm = hash_hkdf(
            'sha256',
            $secret,
            32,
            "WebPush: info\0" . $decode($receiver['publicKey']) . $public,
            $decode($authentication),
        );
        $salt = substr($body, 0, 16);
        $key = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $encrypted = substr($body, 21 + strlen($public));
        $plain = openssl_decrypt(
            substr($encrypted, 0, -16),
            'aes-128-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            substr($encrypted, -16),
        );
        self::assertIsString($plain);
        return json_decode(substr(rtrim($plain, "\0"), 0, -1), true, 8, JSON_THROW_ON_ERROR);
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

<?php

namespace App\Tests\Functional\Notification;

use App\Service\Notification\PushService;
use Doctrine\DBAL\DriverManager;

trait PushSubscriptionsTrait
{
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
}

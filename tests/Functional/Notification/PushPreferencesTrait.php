<?php

namespace App\Tests\Functional\Notification;

use App\Service\Notification\NotificationService;
use App\Service\Notification\PushConfiguration;
use App\Service\Notification\PushService;
use App\Service\Notification\PushValidator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

trait PushPreferencesTrait
{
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
}

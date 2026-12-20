<?php

namespace App\Tests\Functional\Notification;

use App\Kernel;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class NotificationTest extends TestCase
{
    public function testNotificationActionsOnlyChangeTheSignedInUsersHistory(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        $database = $kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $database->fetchOne('SELECT DATABASE()'));

        $email = 'notification.' . bin2hex(random_bytes(8)) . '@example.invalid';
        $otherEmail = 'other.' . $email;

        try {
            $user = $this->insertTeacher($database, $email);
            $otherUser = $this->insertTeacher($database, $otherEmail);
            $ownId = $this->insertNotification($database, $user, 'Un covoiturage a été annulé.');
            $otherId = $this->insertNotification($database, $otherUser, 'Notification privée du second compte.');
            $hidden = $this->insertNotification($database, $user, '<b>Message push</b>');
            $database->update(
                'notification',
                ['masquee_le' => gmdate('Y-m-d H:i:s'), 'type' => 'trajet_message'],
                ['id' => $hidden],
            );
            $database->update('notification', ['type' => 'trajet_message'], ['id' => $otherId]);
            $database->update('notification', ['type' => 'trajet_message'], ['id' => $ownId]);
            $kernel->shutdown();

            $browser = new KernelBrowser($kernel);
            $browser->request('GET', '/notifications?message=' . $hidden);
            self::assertTrue($browser->getResponse()->isRedirect());
            $login = $browser->request('GET', '/connexion');
            $browser->submit(
                $login->filterXPath('//form[@id="login-form"]')->form([
                    'email' => $email,
                    'password' => 'test-password',
                ]),
            );
            self::assertSame(302, $browser->getResponse()->getStatusCode());

            $browser->followRedirect();
            self::assertStringContainsString('&lt;b&gt;Message push&lt;/b&gt;', $browser->getResponse()->getContent());
            $browser->request('GET', '/notifications?message=' . $otherId);
            self::assertStringNotContainsString('Notification privée', $browser->getResponse()->getContent());
            $list = $browser->request('GET', '/notifications');
            self::assertStringNotContainsString('Message push', $browser->getResponse()->getContent());
            self::assertSame(200, $browser->getResponse()->getStatusCode());
            self::assertCount(
                3,
                $list->filterXPath('//a[contains(concat(" ", normalize-space(@class), " "), " notification-link ")]'),
            );
            self::assertSame(
                'Notifications (1 non lue)',
                $list->filterXPath('//a[contains(@class, "notification-link-desktop")]')->attr('aria-label'),
            );
            self::assertStringContainsString(
                'Un covoiturage a été annulé.',
                $list->filterXPath('//ul[@class="notification-list"]')->text(),
            );
            self::assertStringNotContainsString('Notification privée', $browser->getResponse()->getContent());

            for ($i = 1; $i <= 50; ++$i) {
                $id = $this->insertNotification($database, $user, 'Lecture ' . $i);
                $database->update('notification', ['lue_le' => gmdate('Y-m-d H:i:s')], ['id' => $id]);
            }
            $database->executeStatement('UPDATE notification SET cree_le = UTC_TIMESTAMP() WHERE utilisateur_id = ?', [
                $user,
            ]);
            $list = $browser->request('GET', '/notifications?message=' . $hidden . '&page[]=1');
            self::assertCount(50, $list->filter('.notification-item'));
            self::assertCount(0, $list->filter('.notification-unread'));
            self::assertCount(1, $list->selectButton('Tout marquer comme lu'));
            self::assertStringContainsString('Lecture 50', $list->filter('.notification-item')->first()->text());
            $next = $list->selectLink('Page suivante')->link();
            self::assertStringNotContainsString('message=', $next->getUri());
            $list = $browser->click($next);
            self::assertCount(1, $list->filter('.notification-item'));
            self::assertCount(1, $list->filter('.notification-unread'));
            self::assertCount(1, $list->selectLink('Page précédente'));
            $read = $list->filterXPath(sprintf('//form[@action="/notifications/%d/lue"]', $ownId))->form();
            $browser->request('POST', sprintf('/notifications/%d/lue', $otherId), $read->getPhpValues());
            self::assertSame(403, $browser->getResponse()->getStatusCode());

            $browser->submit($read);
            self::assertSame(303, $browser->getResponse()->getStatusCode());
            self::assertNotNull($database->fetchOne('SELECT lue_le FROM notification WHERE id = ?', [$ownId]));
            self::assertNull($database->fetchOne('SELECT lue_le FROM notification WHERE id = ?', [$otherId]));

            $additionalId = $this->insertNotification($database, $user, 'Un autre trajet a été annulé.');
            $list = $browser->followRedirect();
            self::assertSame('Notification marquée comme lue.', $list->filter('.toast-message')->text());
            $browser->submit($list->filterXPath('//form[@action="/notifications/tout-lire"]')->form());
            self::assertSame(303, $browser->getResponse()->getStatusCode());
            self::assertNotNull($database->fetchOne('SELECT lue_le FROM notification WHERE id = ?', [$additionalId]));
            self::assertNull($database->fetchOne('SELECT lue_le FROM notification WHERE id = ?', [$otherId]));

            $list = $browser->followRedirect();
            self::assertSame(
                'Toutes vos notifications sont marquées comme lues.',
                $list->filter('.toast-message')->text(),
            );
            $clearButton = $list->filter('.heading-actions')->selectButton('Vider l’historique');
            self::assertCount(1, $clearButton);
            $browser->submit($clearButton->form());
            self::assertSame(303, $browser->getResponse()->getStatusCode());
            self::assertNotNull($database->fetchOne('SELECT masquee_le FROM notification WHERE id = ?', [$ownId]));
            self::assertNull($database->fetchOne('SELECT masquee_le FROM notification WHERE id = ?', [$otherId]));
            $list = $browser->followRedirect();
            self::assertCount(0, $list->filter('.notification-list'));
            self::assertCount(0, $list->selectButton('Vider l’historique'));
            self::assertSame('Votre historique de notifications a été vidé.', $list->filter('.toast-message')->text());
            foreach ([$hidden, $ownId] as $id) {
                $detail = $browser->request('GET', '/notifications?message=' . $id);
                self::assertCount(0, $detail->filter('.notifications-page article'));
            }
            $newId = $this->insertNotification($database, $user, 'Nouveau message push');
            $database->update(
                'notification',
                ['masquee_le' => gmdate('Y-m-d H:i:s'), 'type' => 'trajet_message'],
                ['id' => $newId],
            );
            $browser->request('GET', '/notifications?message=' . $newId);
            self::assertStringContainsString('Nouveau message push', $browser->getResponse()->getContent());
        } finally {
            $database->executeStatement('DELETE FROM utilisateur WHERE email IN (?, ?)', [$email, $otherEmail]);
            $kernel->shutdown();
        }
    }

    private function insertTeacher(Connection $database, string $email): int
    {
        $database->executeStatement(
            'INSERT INTO utilisateur (email, prenom, nom, mot_de_passe_hash, role, email_verifie_le, approuve_le, cree_le)
             VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())',
            [$email, 'Camille', 'Test', password_hash('test-password', PASSWORD_DEFAULT), 'ROLE_ENSEIGNANT'],
        );

        return (int) $database->lastInsertId();
    }

    private function insertNotification(Connection $database, int $userId, string $content): int
    {
        $database->insert('notification', [
            'utilisateur_id' => $userId,
            'type' => 'trajet_annule',
            'contenu' => $content,
        ]);

        return (int) $database->lastInsertId();
    }
}

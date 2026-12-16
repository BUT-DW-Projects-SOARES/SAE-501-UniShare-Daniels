<?php

namespace App\Tests\Functional\Account;

use App\Security\User;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

trait AccountFormContentionTrait
{
    public static function accountForms(): iterable
    {
        yield 'profil' => ['profil'];
        yield 'notifications' => ['notifications'];
        yield 'confirmation e-mail' => ['confirmation'];
        yield 'thème' => ['theme'];
        yield 'tolérances' => ['compatibilite'];
    }

    #[DataProvider('accountForms')]
    public function testLockedAccountFormShowsRetryAndPreservesChanges(string $action): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = $this->account();
        $id = $user->getId();
        $client->loginUser($user);
        $newEmail = 'nouveau-' . bin2hex(random_bytes(8)) . '@example.invalid';
        $confirmUrl = $action === 'confirmation' ? $this->pendingEmailUrl($id, $newEmail) : null;
        if ($action === 'notifications') {
            $endpoint = 'https://push.example.invalid/' . bin2hex(random_bytes(8));
            $this->database->update(
                'utilisateur',
                [
                    'notifications_site' => 1,
                    'notifications_email' => 1,
                    'notifications_push' => 1,
                ],
                ['id' => $id],
            );
            $this->database->insert('push_subscription', [
                'utilisateur_id' => $id,
                'endpoint' => $endpoint,
                'endpoint_hash' => hash('sha256', $endpoint),
                'p256dh' => str_repeat('A', 87),
                'auth' => str_repeat('A', 22),
                'cree_le' => gmdate('Y-m-d H:i:s'),
            ]);
        }
        $page = $client->request('GET', $confirmUrl ?? '/compte');
        $form = match ($action) {
            'profil' => $page->selectButton('Enregistrer le profil')->form(['first_name' => 'Amina']),
            'notifications' => $page->selectButton('Ne recevoir aucune notification')->form(),
            'confirmation' => $page->selectButton('Confirmer ma nouvelle adresse')->form(),
            'theme' => $page->filter('.desktop-nav .theme-form')->form(),
            'compatibilite' => $page->filter('form[action="/compte/compatibilite"]')->form([
                'attente_max_aller' => 60,
                'attente_max_retour' => 90,
            ]),
        };
        $profileQuery = 'SELECT prenom, email, notifications_site, notifications_email, notifications_push,
            theme_preference, attente_max_aller, attente_max_retour FROM utilisateur WHERE id = ?';
        $before = $this->database->fetchAssociative($profileQuery, [$id]);
        $this->withLockedAccount($id, function () use (
            $action,
            $client,
            $form,
            $before,
            $id,
            $confirmUrl,
            $profileQuery,
        ): void {
            $client->submit($form);
            self::assertSame($before, $this->database->fetchAssociative($profileQuery, [$id]));
            if ($action === 'theme') {
                $cookieNames = array_map(
                    static fn($cookie) => $cookie->getName(),
                    $client->getResponse()->headers->getCookies(),
                );
                self::assertNotContains('unishare_theme', $cookieNames);
            }
            if ($action === 'confirmation') {
                self::assertResponseIsSuccessful();
                self::assertSelectorExists('form[action="' . $confirmUrl . '"]');
                self::assertSame(
                    1,
                    (int) $this->database->fetchOne('SELECT COUNT(*) FROM changement_email WHERE utilisateur_id = ?', [
                        $id,
                    ]),
                );
            } else {
                self::assertResponseRedirects('/compte', 303);
                $client->followRedirect();
            }
            self::assertSelectorTextContains('[role="alert"]', 'Le compte est occupé. Réessayez.');
            if ($action === 'notifications') {
                self::assertSame(
                    1,
                    (int) $this->database->fetchOne('SELECT COUNT(*) FROM push_subscription WHERE utilisateur_id = ?', [
                        $id,
                    ]),
                );
            }
        });

        $client->submit($form);
        self::assertResponseRedirects($action === 'confirmation' ? '/connexion' : '/compte', 303);
        if ($action === 'notifications') {
            self::assertSame(
                ['notifications_site' => false, 'notifications_email' => false, 'notifications_push' => false],
                self::getContainer()->get(\App\Service\Notification\NotificationService::class)->preferences($id),
            );
            self::assertSame(
                0,
                (int) $this->database->fetchOne('SELECT COUNT(*) FROM push_subscription WHERE utilisateur_id = ?', [
                    $id,
                ]),
            );

            return;
        }
        [$field, $expected] = match ($action) {
            'profil' => ['prenom', 'Amina'],
            'theme' => ['theme_preference', 'sombre'],
            'compatibilite' => ['attente_max_aller', '60'],
            'confirmation' => ['email', $newEmail],
        };
        if ($action === 'compatibilite') {
            self::assertSame(
                90,
                (int) $this->database->fetchOne('SELECT attente_max_retour FROM utilisateur WHERE id = ?', [$id]),
            );
        }
        self::assertSame(
            $expected,
            (string) $this->database->fetchOne("SELECT $field FROM utilisateur WHERE id = ?", [$id]),
        );
    }

    public function testInitialRegistrationAndAdminResetHandleContention(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = $this->account();
        $id = $user->getId();
        $email = $user->getUserIdentifier();
        $pendingEmail = 'bloque-' . bin2hex(random_bytes(8)) . '@example.invalid';
        $page = $client->request('GET', '/inscription');
        $form = $page->selectButton('Créer mon compte')->form([
            'first_name' => 'Camille',
            'last_name' => 'Test',
            'ade_identifier' => 'HAG-123',
            'email' => $pendingEmail,
        ]);
        $this->withCompetingTransaction(
            static function (Connection $locker) use ($pendingEmail): void {
                $locker->insert('utilisateur', [
                    'email' => $pendingEmail,
                    'prenom' => 'Camille',
                    'nom' => 'Test',
                    'role' => 'ROLE_ENSEIGNANT',
                    'mot_de_passe_hash' => 'fixture',
                    'cree_le' => gmdate('Y-m-d H:i:s'),
                ]);
            },
            function () use ($client, $form, $pendingEmail): void {
                self::assertFalse(
                    $this->database->fetchOne('SELECT id FROM utilisateur WHERE email = ?', [$pendingEmail]),
                );
                $client->submit($form);
                self::assertResponseRedirects('/attente-validation', 303);
                $client->followRedirect();
                self::assertSelectorTextContains('[role="status"]', 'Si votre compte est');
                self::assertSelectorNotExists('[role="alert"]');
            },
        );

        try {
            $client->submit($form);
        } finally {
            $created = $this->database->fetchOne('SELECT id FROM utilisateur WHERE email = ?', [$pendingEmail]);
            if ($created !== false) {
                $this->ids[] = (int) $created;
            }
        }
        self::assertResponseRedirects('/attente-validation', 303);
        self::assertNotFalse($created);
        self::assertSame(
            1,
            (int) $this->database->fetchOne('SELECT COUNT(*) FROM jeton_compte WHERE utilisateur_id = ?', [$created]),
        );

        $admin = $this->account();
        $this->database->update('utilisateur', ['role' => 'ROLE_ADMIN'], ['id' => $admin->getId()]);
        $client->loginUser(
            new User($admin->getId(), $admin->getUserIdentifier(), 'Admin Test', 'ROLE_ADMIN', $admin->getPassword()),
        );
        $page = $client->request('GET', '/admin/utilisateurs?q=' . urlencode($email));
        $form = $page->filter('form[action="/admin/utilisateurs/' . $id . '/reinitialiser"]')->form();
        $this->withLockedAccount($id, function () use ($client, $form, $id): void {
            $client->submit($form);
            self::assertResponseRedirects('/admin/utilisateurs', 303);
            $client->followRedirect();
            self::assertSelectorTextContains('[role="alert"]', 'Le compte est occupé.');
            self::assertSame(
                0,
                (int) $this->database->fetchOne('SELECT COUNT(*) FROM jeton_compte WHERE utilisateur_id = ?', [$id]),
            );
        });
    }

    public static function publicAccountForms(): iterable
    {
        yield 'renvoi de validation' => ['resend'];
        yield 'validation' => ['verify'];
        yield 'demande de réinitialisation' => ['forgotten'];
        yield 'réinitialisation' => ['reset'];
    }

    #[DataProvider('publicAccountForms')]
    public function testPublicAccountFormsHandleContention(string $action): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = $this->account();
        $id = $user->getId();
        $registration = in_array($action, ['resend', 'verify'], true);
        $emailRequest = in_array($action, ['resend', 'forgotten'], true);
        $token = bin2hex(random_bytes(32));
        $digest = hash('sha256', $token);
        if ($registration) {
            $this->database->update('utilisateur', ['email_verifie_le' => null, 'approuve_le' => null], ['id' => $id]);
        }
        $this->database->insert('jeton_compte', [
            'utilisateur_id' => $id,
            'type' => $registration ? 'validation_email' : 'reinitialisation',
            'jeton_hash' => $digest,
            'expire_le' => gmdate('Y-m-d H:i:s', time() + 1800),
        ]);
        [$path, $button] = match ($action) {
            'resend' => ['/attente-validation', 'Renvoyer le lien de confirmation'],
            'verify' => ['/validation/' . $token, 'Confirmer mon adresse e-mail'],
            'forgotten' => ['/mot-de-passe-oublie', 'Envoyer le lien'],
            'reset' => ['/reset-mot-de-passe/' . $token, 'Changer mon mot de passe'],
        };
        $page = $client->request('GET', $path);
        $fields = match ($action) {
            'resend', 'forgotten' => ['email' => $user->getUserIdentifier()],
            'verify' => ['password' => 'nouveau-secret-12345'],
            'reset' => [
                'password' => 'nouveau-secret-12345',
                'password_confirmation' => 'nouveau-secret-12345',
            ],
        };
        $form = $page->selectButton($button)->form($fields);

        $this->withLockedAccount($id, function () use (
            $action,
            $client,
            $form,
            $path,
            $emailRequest,
            $digest,
            $id,
        ): void {
            $client->submit($form);
            if ($action === 'resend') {
                self::assertResponseRedirects($path, 303);
                $client->followRedirect();
            }
            self::assertResponseIsSuccessful();
            if ($emailRequest) {
                self::assertSelectorTextContains('[role="status"]', 'Si votre compte est');
                self::assertSelectorNotExists('[role="alert"]');
            } else {
                self::assertSelectorTextContains('[role="alert"]', 'Réessayez dans un instant.');
                self::assertSelectorExists('form[action="' . $path . '"]');
            }
            self::assertNull(
                $this->database->fetchOne('SELECT utilise_le FROM jeton_compte WHERE jeton_hash = ?', [$digest]),
            );
            self::assertSame(
                1,
                (int) $this->database->fetchOne('SELECT COUNT(*) FROM jeton_compte WHERE utilisateur_id = ?', [$id]),
            );
        });

        if (!$emailRequest) {
            $client->submit($form);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains(
                $registration ? 'h1' : '[role="status"]',
                $registration ? 'Adresse e-mail confirmée' : 'Votre mot de passe a été changé.',
            );
        }
    }
}

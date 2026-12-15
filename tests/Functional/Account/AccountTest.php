<?php

namespace App\Tests\Functional\Account;

use App\Security\User;
use App\Service\Admin\AdminUserService;
use App\Service\Security\AccountProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Email;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class AccountTest extends WebTestCase
{
    private Connection $database;
    private array $ids = [];
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            foreach ($this->ids as $id) {
                $this->database->delete('utilisateur', ['id' => $id]);
            }
        }
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    public function testAccountDisplaysTheLatestAdeAttemptForAnExistingCalendar(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = $this->account();
        $this->database->insert('calendrier_ade', [
            'utilisateur_id' => $user->getId(),
            'url_ical_chiffree' => '',
            'statut_sync' => 'reussi',
            'derniere_reussite_le' => '2026-11-17 12:00:00',
            'derniere_tentative_le' => '2026-11-18 08:45:00',
        ]);
        $client->loginUser($user);
        self::getContainer()->get('twig')->enableStrictVariables();
        $page = $client->request('GET', '/compte');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Dernière tentative', $page->filter('#account')->text());
        self::assertStringContainsString('18/11/2026 à 09:45', $page->filter('#account')->text());
        self::assertStringContainsString('17/11/2026 à 13:00', $page->filter('#account')->text());
    }

    public function testProfileUpdatePersistsAndRejectsInvalidCsrf(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = $this->account();
        $client->loginUser($user);

        $client->request('POST', '/compte/modifier/profil', [
            '_csrf_token' => 'incorrect',
            'first_name' => 'Mallory',
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(
            'Camille',
            $this->database->fetchOne('SELECT prenom FROM utilisateur WHERE id = ?', [$user->getId()]),
        );

        $page = $client->request('GET', '/compte');
        self::assertResponseIsSuccessful();
        $profileForm = $page->selectButton('Enregistrer le profil')->form();
        self::assertSame(0, $page->filter('form[action$="/profil"] [name="notifications_email"]')->count());
        $client->submit($page->selectButton('Ne recevoir aucune notification')->form());
        self::assertResponseRedirects('/compte', 303);
        $client->request('POST', '/compte/modifier/profil', [
            '_csrf_token' => $profileForm['_csrf_token']->getValue(),
            'first_name' => 'Amina',
            'last_name' => 'Schmitt',
            'ade_identifier' => 'HAG-4321',
            'notifications_email' => '1',
        ]);
        self::assertResponseRedirects('/compte', 303);
        $profile = $this->database->fetchAssociative(
            'SELECT prenom, nom, ade_identifiant, notifications_email FROM utilisateur WHERE id = ?',
            [$user->getId()],
        );
        self::assertSame('Amina', $profile['prenom']);
        self::assertSame('Schmitt', $profile['nom']);
        self::assertSame('HAG-4321', $profile['ade_identifiant']);
        self::assertSame(0, (int) $profile['notifications_email']);
    }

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

    public function testAuthenticatedPreferenceFormsCannotWriteAfterSuspension(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $admin = $this->account();
        $this->database->update('utilisateur', ['role' => 'ROLE_ADMIN'], ['id' => $admin->getId()]);
        $services = self::getContainer();
        $dispatcher = $services->get('event_dispatcher');
        foreach (['/theme', '/compte/compatibilite'] as $path) {
            $user = $this->account();
            $id = $user->getId();
            $client->loginUser($user);
            $page = $client->request('GET', '/compte');
            $form =
                $path === '/theme'
                    ? $page->filter('.desktop-nav .theme-form')->form()
                    : $page->filter('form[action="/compte/compatibilite"]')->form([
                        'attente_max_aller' => 60,
                        'attente_max_retour' => 90,
                    ]);
            $sql = 'SELECT theme_preference, attente_max_aller, attente_max_retour FROM utilisateur WHERE id = ?';
            $before = $this->database->fetchAssociative($sql, [$id]);
            $request = null;
            $listener = static function (ControllerEvent $event) use ($services, $admin, $id, $path, &$request): void {
                if (!$event->getRequest()->isMethod('POST') || $event->getRequest()->getPathInfo() !== $path) {
                    return;
                }
                $request = $event->getRequest();
                self::assertSame($id, $services->get('security.helper')->getUser()->getId());
                self::assertTrue(
                    $services->get(AdminUserService::class)->changeUser($admin->getId(), $id, 'suspendre'),
                );
            };
            $dispatcher->addListener(KernelEvents::CONTROLLER, $listener);
            try {
                $client->submit($form);
            } finally {
                $dispatcher->removeListener(KernelEvents::CONTROLLER, $listener);
            }

            self::assertNotNull($request);
            self::assertResponseRedirects('/compte', 303);
            self::assertSame(
                ['Le compte a changé. Réessayez.'],
                $request->getSession()->getFlashBag()->peek('account_error'),
            );
            $cookieNames = array_map(
                static fn($cookie) => $cookie->getName(),
                $client->getResponse()->headers->getCookies(),
            );
            self::assertNotContains('unishare_theme', $cookieNames);
            self::assertSame($before, $this->database->fetchAssociative($sql, [$id]));
        }
    }

    public function testSuspensionPreventsRequestingEmailBeforeOrAfterDelivery(): void
    {
        self::createClient();
        $admin = $this->account();
        $this->database->update('utilisateur', ['role' => 'ROLE_ADMIN'], ['id' => $admin->getId()]);
        $adminUsers = self::getContainer()->get(AdminUserService::class);

        foreach ([false, true] as $duringDelivery) {
            $user = $this->account();
            $id = $user->getId();
            $this->pendingEmailUrl($id, 'ancien-' . bin2hex(random_bytes(8)) . '@example.invalid');
            $before = $this->database->fetchAssociative('SELECT * FROM changement_email WHERE utilisateur_id = ?', [
                $id,
            ]);
            $sent = 0;
            $suspend = static function () use ($adminUsers, $admin, $id): void {
                self::assertTrue($adminUsers->changeUser($admin->getId(), $id, 'suspendre'));
            };
            if (!$duringDelivery) {
                $suspend();
            }
            $profile = $this->emailProfile(static function () use (&$sent, $suspend, $duringDelivery): void {
                ++$sent;
                if ($duringDelivery) {
                    $suspend();
                }
            });

            try {
                $profile->requestEmail(
                    $id,
                    'profil-secret-12345',
                    'autre-' . bin2hex(random_bytes(8)) . '@example.invalid',
                );
                self::fail('Le changement d’adresse doit être refusé après suspension.');
            } catch (\DomainException $error) {
                self::assertStringContainsString('a changé. Réessayez.', $error->getMessage());
            }
            self::assertSame((int) $duringDelivery, $sent);
            self::assertSame(
                $before,
                $this->database->fetchAssociative('SELECT * FROM changement_email WHERE utilisateur_id = ?', [$id]),
            );
        }
    }

    public function testAuthenticatedPasswordAndEmailConfirmationCannotCompleteAfterSuspension(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $admin = $this->account();
        $this->database->update('utilisateur', ['role' => 'ROLE_ADMIN'], ['id' => $admin->getId()]);
        $services = self::getContainer();
        $dispatcher = $services->get('event_dispatcher');
        foreach (['password', 'email'] as $action) {
            $user = $this->account();
            $id = $user->getId();
            $this->database->insert('jeton_compte', [
                'utilisateur_id' => $id,
                'type' => 'reinitialisation',
                'jeton_hash' => bin2hex(random_bytes(32)),
                'expire_le' => gmdate('Y-m-d H:i:s', time() + 3600),
            ]);
            $confirmUrl = $this->pendingEmailUrl($id, 'nouveau-' . bin2hex(random_bytes(8)) . '@example.invalid');
            $client->loginUser($user);
            $page = $client->request('GET', $action === 'email' ? $confirmUrl : '/compte');
            $form =
                $action === 'email'
                    ? $page->selectButton('Confirmer ma nouvelle adresse')->form()
                    : $page->selectButton('Changer mon mot de passe')->form([
                        'current_password' => 'profil-secret-12345',
                        'password' => 'nouveau-secret-12345',
                        'password_confirmation' => 'nouveau-secret-12345',
                    ]);
            $path = $action === 'email' ? $confirmUrl : '/compte/modifier/mot-de-passe';
            $request = null;
            $listener = static function (ControllerEvent $event) use ($services, $admin, $id, $path, &$request): void {
                if (!$event->getRequest()->isMethod('POST') || $event->getRequest()->getPathInfo() !== $path) {
                    return;
                }
                $request = $event->getRequest();
                self::assertSame($id, $services->get('security.helper')->getUser()->getId());
                self::assertTrue(
                    $services->get(AdminUserService::class)->changeUser($admin->getId(), $id, 'suspendre'),
                );
            };
            $dispatcher->addListener(KernelEvents::CONTROLLER, $listener);
            try {
                $client->submit($form);
            } finally {
                $dispatcher->removeListener(KernelEvents::CONTROLLER, $listener);
            }
            self::assertNotNull($request);
            if ($action === 'email') {
                self::assertResponseIsSuccessful();
                self::assertSelectorTextContains(
                    '[role="alert"]',
                    'Ce compte ne peut plus confirmer un changement d’adresse pour le moment.',
                );
                self::assertSelectorNotExists('.auth-error');
            } else {
                self::assertResponseRedirects('/compte', 303);
                self::assertSame(
                    ['Le compte a changé. Réessayez.'],
                    $request->getSession()->getFlashBag()->peek('account_error'),
                );
            }
            self::assertSame(
                [
                    'email' => $user->getUserIdentifier(),
                    'mot_de_passe_hash' => $user->getPassword(),
                ],
                $this->database->fetchAssociative('SELECT email, mot_de_passe_hash FROM utilisateur WHERE id = ?', [
                    $id,
                ]),
            );
            self::assertSame(
                1,
                (int) $this->database->fetchOne('SELECT COUNT(*) FROM jeton_compte WHERE utilisateur_id = ?', [$id]),
            );
            self::assertSame(
                1,
                (int) $this->database->fetchOne('SELECT COUNT(*) FROM changement_email WHERE utilisateur_id = ?', [
                    $id,
                ]),
            );
        }
    }

    public function testPasswordAndResetTokenInvalidationRollBackTogether(): void
    {
        self::createClient();
        $user = $this->account();
        $id = $user->getId();
        $this->database->insert('jeton_compte', [
            'utilisateur_id' => $id,
            'type' => 'reinitialisation',
            'jeton_hash' => bin2hex(random_bytes(32)),
            'expire_le' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);
        $services = self::getContainer();
        $events = $services->get('doctrine')->getManager()->getEventManager();
        $profile = $services->get(AccountProfile::class);
        $failure = new \RuntimeException('Échec de l’invalidation du jeton');
        $listener = new class ($failure) {
            public function __construct(private \RuntimeException $failure) {}
            public function onFlush(): void
            {
                throw $this->failure;
            }
        };
        $events->addEventListener([Events::onFlush], $listener);
        try {
            $profile->changePassword($id, 'profil-secret-12345', 'nouveau-secret-12345');
            self::fail('La sauvegarde doit signaler l’échec de l’invalidation.');
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        } finally {
            $events->removeEventListener([Events::onFlush], $listener);
        }
        self::assertSame(
            $user->getPassword(),
            $this->database->fetchOne('SELECT mot_de_passe_hash FROM utilisateur WHERE id = ?', [$id]),
        );
        self::assertSame(
            1,
            (int) $this->database->fetchOne('SELECT COUNT(*) FROM jeton_compte WHERE utilisateur_id = ?', [$id]),
        );

        $profile->changePassword($id, 'profil-secret-12345', 'nouveau-secret-12345');
        $hash = $this->database->fetchOne('SELECT mot_de_passe_hash FROM utilisateur WHERE id = ?', [$id]);
        self::assertTrue(password_verify('nouveau-secret-12345', $hash));
        self::assertSame(
            0,
            (int) $this->database->fetchOne('SELECT COUNT(*) FROM jeton_compte WHERE utilisateur_id = ?', [$id]),
        );
    }

    public function testPasswordChangeRejectsWrongPasswordThenRequiresNewLogin(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = $this->account();
        $client->loginUser($user);

        $page = $client->request('GET', '/compte');
        $client->submit(
            $page->selectButton('Changer mon mot de passe')->form([
                'current_password' => 'incorrect',
                'password' => 'nouveau-secret-12345',
                'password_confirmation' => 'nouveau-secret-12345',
            ]),
        );
        self::assertResponseRedirects('/compte', 303);
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Le mot de passe actuel est incorrect.');

        $page = $client->request('GET', '/compte');
        $client->submit(
            $page->selectButton('Changer mon mot de passe')->form([
                'current_password' => 'profil-secret-12345',
                'password' => 'nouveau-secret-12345',
                'password_confirmation' => 'nouveau-secret-12345',
            ]),
        );
        self::assertResponseRedirects('/connexion', 303);
        $hash = $this->database->fetchOne('SELECT mot_de_passe_hash FROM utilisateur WHERE id = ?', [$user->getId()]);
        self::assertTrue(password_verify('nouveau-secret-12345', $hash));
        $client->request('GET', '/compte');
        self::assertResponseRedirects('/connexion');
    }

    public function testEmailChangeWaitsForConfirmationAndIsBoundToTheOwner(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $owner = $this->account();
        $other = $this->account();
        $client->loginUser($owner);
        $messages = [];
        self::getContainer()
            ->get('event_dispatcher')
            ->addListener(MessageEvent::class, static function (MessageEvent $event) use (&$messages): void {
                $messages[] = $event->getMessage();
            });

        $newEmail = 'nouveau-' . bin2hex(random_bytes(8)) . '@example.invalid';
        $page = $client->request('GET', '/compte');
        $client->submit(
            $page->selectButton('Confirmer la nouvelle adresse')->form([
                'email' => $newEmail,
                'current_password' => 'profil-secret-12345',
            ]),
        );
        self::assertResponseRedirects('/compte', 303);
        self::assertCount(1, $messages);
        self::assertInstanceOf(Email::class, $messages[0]);
        self::assertSame($newEmail, $messages[0]->getTo()[0]->getAddress());
        self::assertSame(
            1,
            preg_match('~/compte/confirmer-email/([a-f0-9]{64})~', $messages[0]->getTextBody(), $match),
        );
        self::assertSame(
            $owner->getUserIdentifier(),
            $this->database->fetchOne('SELECT email FROM utilisateur WHERE id = ?', [$owner->getId()]),
        );

        $client->loginUser($other);
        $page = $client->request('GET', $match[0]);
        $client->submit($page->selectButton('Confirmer ma nouvelle adresse')->form());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[role="alert"]', 'ne correspond pas à votre compte');
        self::assertSame(
            $owner->getUserIdentifier(),
            $this->database->fetchOne('SELECT email FROM utilisateur WHERE id = ?', [$owner->getId()]),
        );

        $client->loginUser($owner);
        $page = $client->request('GET', $match[0]);
        $client->submit($page->selectButton('Confirmer ma nouvelle adresse')->form());
        self::assertResponseRedirects('/connexion', 303);
        self::assertSame(
            $newEmail,
            $this->database->fetchOne('SELECT email FROM utilisateur WHERE id = ?', [$owner->getId()]),
        );
        self::assertFalse(
            $this->database->fetchOne('SELECT utilisateur_id FROM changement_email WHERE utilisateur_id = ?', [
                $owner->getId(),
            ]),
        );
    }

    public function testAvatarUploadIsReencodedAndCanBeRemoved(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = $this->account();
        $client->loginUser($user);
        $path = tempnam(sys_get_temp_dir(), 'unishare-photo-');
        $this->temporaryFiles[] = $path;
        $image = imagecreatetruecolor(4, 4);
        imagepng($image, $path);
        imagedestroy($image);

        $page = $client->request('GET', '/compte');
        $form = $page->selectButton('Enregistrer la photo')->form();
        $form['avatar']->upload($path);
        $client->submit($form);
        self::assertResponseRedirects('/compte', 303);
        $client->request('GET', '/compte/photo/' . $user->getId());
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));
        self::assertNotFalse(getimagesizefromstring($client->getResponse()->getContent()));

        $page = $client->request('GET', '/compte');
        self::assertCount(
            1,
            $page->filter('.account-card-actions > form + button[form="account-avatar-form"].primary'),
        );
        $client->submit($page->selectButton('Supprimer ma photo')->form());
        self::assertResponseRedirects('/compte', 303);
        $client->request('GET', '/compte/photo/' . $user->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testAuthenticatedProfileRequestsCannotRestoreAnonymisedData(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $admin = $this->account();
        $this->database->update('utilisateur', ['role' => 'ROLE_ADMIN'], ['id' => $admin->getId()]);
        $services = self::getContainer();
        $dispatcher = $services->get('event_dispatcher');
        foreach (['profil', 'photo', 'supprimer-photo', 'preferences'] as $action) {
            $user = $this->account();
            $services->get(AccountProfile::class)->changeAvatar($user->getId(), $this->profileImage());
            $client->loginUser($user);
            $page = $client->request('GET', '/compte');
            $path = $action === 'preferences' ? '/notifications/preferences' : '/compte/modifier/' . $action;
            if ($action === 'preferences') {
                $form = $page->selectButton('Enregistrer mes préférences')->form(['notifications_email' => '1']);
            } elseif ($action === 'profil') {
                $form = $page->selectButton('Enregistrer le profil')->form([
                    'first_name' => 'Identité',
                    'last_name' => 'Rétablie',
                ]);
            } else {
                $form = $page
                    ->selectButton($action === 'photo' ? 'Enregistrer la photo' : 'Supprimer ma photo')
                    ->form();
                if ($action === 'photo') {
                    $form['avatar']->upload($this->profileImage()->getPathname());
                }
            }
            $request = null;
            $listener = function (ControllerEvent $event) use ($path, $admin, $user, $services, &$request): void {
                if ($event->getRequest()->getPathInfo() !== $path) {
                    return;
                }
                $request = $event->getRequest();
                self::assertSame($user->getId(), $services->get('security.helper')->getUser()->getId());
                self::assertTrue(
                    $services->get(AdminUserService::class)->changeUser($admin->getId(), $user->getId(), 'anonymiser'),
                );
            };
            $dispatcher->addListener(KernelEvents::CONTROLLER, $listener);
            try {
                $client->submit($form);
            } finally {
                $dispatcher->removeListener(KernelEvents::CONTROLLER, $listener);
            }
            self::assertNotNull($request, 'Anonymisation must happen after authentication of the real POST.');
            self::assertResponseRedirects('/compte', 303);
            self::assertSame(
                [
                    $action === 'preferences'
                        ? 'Reconnectez-vous pour modifier les notifications.'
                        : 'Le compte a changé. Réessayez.',
                ],
                $request->getSession()->getFlashBag()->peek('account_error'),
            );
            self::assertSame([], $request->getSession()->getFlashBag()->peek('account_success'));
            $this->assertAnonymisedProfile($user->getId());
        }
    }

    public function testProfileMutationsHoldTheUserLockUntilFlushAndAnonymisationStillWinsAfterCommit(): void
    {
        self::createClient();
        $admin = $this->account();
        $this->database->update('utilisateur', ['role' => 'ROLE_ADMIN'], ['id' => $admin->getId()]);
        $services = self::getContainer();
        $profile = $services->get(AccountProfile::class);
        $events = $services->get('doctrine')->getManager()->getEventManager();
        $second = DriverManager::getConnection($this->database->getParams());
        self::assertStringEndsWith('_test', (string) $second->fetchOne('SELECT DATABASE()'));
        self::assertNotSame(
            $this->database->fetchOne('SELECT CONNECTION_ID()'),
            $second->fetchOne('SELECT CONNECTION_ID()'),
        );
        $second->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            foreach (['identity', 'avatar', 'remove'] as $action) {
                $user = $this->account();
                if ($action === 'remove') {
                    $profile->changeAvatar($user->getId(), $this->profileImage());
                }
                $listener = new class ($this->database, $second, $user->getId()) {
                    public bool $blocked = false;
                    public function __construct(
                        private Connection $first,
                        private Connection $second,
                        private int $id,
                    ) {}
                    public function onFlush(): void
                    {
                        AccountTest::assertTrue($this->first->isTransactionActive());
                        try {
                            $this->second->update(
                                'utilisateur',
                                ['anonymise_le' => gmdate('Y-m-d H:i:s')],
                                ['id' => $this->id],
                            );
                            AccountTest::fail('A concurrent anonymisation must wait for the profile transaction.');
                        } catch (LockWaitTimeoutException) {
                            $this->blocked = true;
                        }
                    }
                };
                $events->addEventListener([Events::onFlush], $listener);
                try {
                    match ($action) {
                        'identity' => $profile->changeIdentity($user->getId(), 'Amina', 'Schmitt', 'ADE-4321'),
                        'avatar' => $profile->changeAvatar($user->getId(), $this->profileImage()),
                        'remove' => $profile->changeAvatar($user->getId(), null),
                    };
                } finally {
                    $events->removeEventListener([Events::onFlush], $listener);
                }
                self::assertTrue($listener->blocked, 'The second connection must observe the production user lock.');
                self::assertFalse($this->database->isTransactionActive());
                $row = $second->fetchAssociative(
                    'SELECT prenom, avatar, avatar_mime, anonymise_le FROM utilisateur WHERE id = ?',
                    [$user->getId()],
                );
                self::assertNull($row['anonymise_le']);
                self::assertSame($action === 'identity' ? 'Amina' : 'Camille', $row['prenom']);
                self::assertSame($action === 'avatar' ? 'image/png' : null, $row['avatar_mime']);
                if ($action === 'avatar') {
                    self::assertNotNull($row['avatar']);
                } else {
                    self::assertNull($row['avatar']);
                }
                self::assertTrue(
                    $services->get(AdminUserService::class)->changeUser($admin->getId(), $user->getId(), 'anonymiser'),
                );
                $this->assertAnonymisedProfile($user->getId());
            }
        } finally {
            $second->close();
        }
    }

    public function testInactiveAndMissingProfilesRejectAllProtectedMutationsWithoutChanges(): void
    {
        self::createClient();
        $profile = self::getContainer()->get(AccountProfile::class);
        foreach (['email_verifie_le', 'approuve_le', 'suspendu_le', 'anonymise_le', 'missing'] as $state) {
            $user = $this->account();
            $id = $user->getId();
            $profile->changeAvatar($id, $this->profileImage());
            if ($state === 'missing') {
                $this->database->delete('utilisateur', ['id' => $id]);
            } else {
                if ($state === 'email_verifie_le') {
                    $this->database->update('utilisateur', ['approuve_le' => null], ['id' => $id]);
                }
                $this->database->update(
                    'utilisateur',
                    [
                        $state => in_array($state, ['email_verifie_le', 'approuve_le'], true)
                            ? null
                            : gmdate('Y-m-d H:i:s'),
                    ],
                    ['id' => $id],
                );
            }
            $before = $this->database->fetchAssociative('SELECT * FROM utilisateur WHERE id = ?', [$id]);
            foreach (['identity', 'avatar', 'remove'] as $action) {
                try {
                    match ($action) {
                        'identity' => $profile->changeIdentity($id, 'Changed', 'Name', 'ADE-CHANGED'),
                        'avatar' => $profile->changeAvatar($id, $this->profileImage()),
                        'remove' => $profile->changeAvatar($id, null),
                    };
                    self::fail('An inactive or missing profile must reject the mutation.');
                } catch (\DomainException $error) {
                    self::assertSame('Le compte a changé. Réessayez.', $error->getMessage());
                }
                self::assertSame(
                    $before,
                    $this->database->fetchAssociative('SELECT * FROM utilisateur WHERE id = ?', [$id]),
                );
            }
        }
    }

    public function testInvalidProfileValuesAndPhotosLeaveThePreviousDataIntact(): void
    {
        self::createClient();
        $user = $this->account();
        $id = $user->getId();
        $profile = self::getContainer()->get(AccountProfile::class);
        $profile->changeAvatar($id, $this->profileImage());
        $before = $this->database->fetchAssociative('SELECT * FROM utilisateur WHERE id = ?', [$id]);
        foreach (['', str_repeat('A', 101), "Invalid\nName"] as $first) {
            try {
                $profile->changeIdentity($id, $first, 'Valid', 'ADE-VALID');
                self::fail('Invalid identity must be rejected.');
            } catch (\DomainException) {
                self::assertSame(
                    $before,
                    $this->database->fetchAssociative('SELECT * FROM utilisateur WHERE id = ?', [$id]),
                );
            }
        }
        $invalid = tempnam(sys_get_temp_dir(), 'unishare-invalid-photo-');
        $this->temporaryFiles[] = $invalid;
        file_put_contents($invalid, 'This is not an image.');
        $oversized = tempnam(sys_get_temp_dir(), 'unishare-large-photo-');
        $this->temporaryFiles[] = $oversized;
        file_put_contents($oversized, str_repeat('A', 1_000_001));
        foreach (
            [
                new UploadedFile($invalid, 'invalid.png', null, null, true),
                new UploadedFile($oversized, 'large.png', null, null, true),
                $this->profileImage(2001),
            ]
            as $file
        ) {
            try {
                $profile->changeAvatar($id, $file);
                self::fail('Invalid photo must be rejected.');
            } catch (\DomainException) {
                self::assertSame(
                    $before,
                    $this->database->fetchAssociative('SELECT * FROM utilisateur WHERE id = ?', [$id]),
                );
            }
        }
    }

    private function profileImage(int $width = 4): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'unishare-profile-');
        $this->temporaryFiles[] = $path;
        $image = imagecreatetruecolor($width, 4);
        imagepng($image, $path);
        imagedestroy($image);

        return new UploadedFile($path, 'profile.png', 'image/png', null, true);
    }

    private function assertAnonymisedProfile(int $id): void
    {
        $row = $this->database->fetchAssociative(
            'SELECT prenom, nom, ade_identifiant, avatar, avatar_mime, notifications_email, notifications_push, anonymise_le FROM utilisateur WHERE id = ?',
            [$id],
        );
        self::assertSame('Utilisateur', $row['prenom']);
        self::assertSame('Supprimé', $row['nom']);
        self::assertNull($row['ade_identifiant']);
        self::assertNull($row['avatar']);
        self::assertNull($row['avatar_mime']);
        self::assertSame(0, (int) $row['notifications_email']);
        self::assertSame(0, (int) $row['notifications_push']);
        self::assertNotNull($row['anonymise_le']);
    }

    public function testAdeRejectsAnInvalidResourceNumberAndShowsTheError(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = $this->account();
        $client->loginUser($user);
        $page = $client->request('GET', '/compte');
        $client->submit(
            $page->selectButton('Enregistrer et synchroniser le calendrier')->form([
                'calendar_resource' => 'https://adecons.unistra.fr/',
            ]),
        );
        self::assertResponseRedirects('/compte', 303);
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Saisissez l’ID utilisateur ADE');
    }

    public function testRemovingPlanningDeletesOnlyItsOwnersImportedData(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $owner = $this->account();
        $other = $this->account();
        $calendars = [];
        foreach ([$owner, $other] as $user) {
            $this->database->insert('calendrier_ade', [
                'utilisateur_id' => $user->getId(),
                'url_ical_chiffree' => '',
                'statut_sync' => 'reussi',
            ]);
            $calendar = (int) $this->database->lastInsertId();
            $calendars[] = $calendar;
            $this->database->insert('creneau_cours', [
                'calendrier_id' => $calendar,
                'uid_ical' => 'test',
                'identifiant_occurrence' => 'test',
                'date_locale' => '2026-11-17',
                'debut_utc' => '2026-11-17 08:00:00',
                'fin_utc' => '2026-11-17 09:00:00',
            ]);
        }
        $client->loginUser($owner);
        $client->request('POST', '/compte/modifier/supprimer-calendrier', ['_csrf_token' => 'incorrect']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(
            2,
            (int) $this->database->fetchOne('SELECT COUNT(*) FROM calendrier_ade WHERE id IN (?, ?)', $calendars),
        );
        $page = $client->request('GET', '/compte');
        self::assertCount(
            1,
            $page->filter(
                '.account-card-actions > .account-calendar-delete + button[form="account-calendar-form"].primary',
            ),
        );
        $client->submit($page->selectButton('Supprimer mon planning')->form());
        self::assertResponseRedirects('/compte', 303);
        self::assertFalse($this->database->fetchOne('SELECT id FROM calendrier_ade WHERE id = ?', [$calendars[0]]));
        self::assertSame(
            0,
            (int) $this->database->fetchOne('SELECT COUNT(*) FROM creneau_cours WHERE calendrier_id = ?', [
                $calendars[0],
            ]),
        );
        self::assertSame(
            1,
            (int) $this->database->fetchOne('SELECT COUNT(*) FROM creneau_cours WHERE calendrier_id = ?', [
                $calendars[1],
            ]),
        );
        $client->followRedirect();
        self::assertSelectorNotExists('.account-calendar-delete');
        self::assertSelectorTextContains('.toast-success', 'Votre planning et son lien ADE ont été supprimés.');
    }

    public function testCompatibilityPreferencesAreIsolatedValidatedAndCsrfProtected(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $owner = $this->account();
        $other = $this->account();
        $client->loginUser($owner);
        $read = fn(int $id): array => array_map(
            'intval',
            $this->database->fetchAssociative(
                'SELECT attente_max_aller, attente_max_retour, notifications_email, notifications_push FROM utilisateur WHERE id = ?',
                [$id],
            ),
        );
        $initial = $read($owner->getId());
        self::assertSame(240, $initial['attente_max_aller']);
        self::assertSame(240, $initial['attente_max_retour']);
        $client->request('POST', '/compte/compatibilite', [
            '_csrf_token' => 'invalid',
            'attente_max_aller' => '30',
            'attente_max_retour' => '240',
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame($initial, $read($owner->getId()));
        $page = $client->request('GET', '/compte');
        self::assertStringContainsString('no-store', $client->getResponse()->headers->get('Cache-Control'));
        $token = $page
            ->filter('#compatibility-morning')
            ->ancestors()
            ->filter('form')
            ->filter('input[name="_csrf_token"]')
            ->attr('value');
        foreach (
            [[14, 120], [120, 241], ['30.5', 120], ['3e1', 120], ['', 120], [null, 120], [['30'], 120], [30, 'invalid']]
            as [$morning, $evening]
        ) {
            $client->request('POST', '/compte/compatibilite', [
                '_csrf_token' => $token,
                'attente_max_aller' => $morning,
                'attente_max_retour' => $evening,
            ]);
            self::assertResponseRedirects('/compte', 303);
            self::assertSame($initial, $read($owner->getId()));
            $client->followRedirect();
            self::assertSelectorTextContains('.toast-error', '15 à 240 minutes');
        }
        $client->request('POST', '/compte/compatibilite', [
            '_csrf_token' => $token,
            'attente_max_aller' => '30',
            'attente_max_retour' => '240',
            'user_id' => $other->getId(),
            'notifications_email' => 0,
            'notifications_push' => 1,
        ]);
        self::assertResponseRedirects('/compte', 303);
        $page = $client->followRedirect();
        self::assertSelectorTextContains('.toast-success', 'Vos conseils de compatibilité ont été enregistrés.');
        self::assertSame('30', $page->filter('#compatibility-morning')->attr('value'));
        self::assertSame('240', $page->filter('#compatibility-evening')->attr('value'));
        self::assertSame(
            array_replace($initial, ['attente_max_aller' => 30, 'attente_max_retour' => 240]),
            $read($owner->getId()),
        );
        self::assertSame($initial, $read($other->getId()));
        $client->loginUser($other);
        $page = $client->request('GET', '/compte');
        self::assertSame('240', $page->filter('#compatibility-morning')->attr('value'));
        self::assertSame('240', $page->filter('#compatibility-evening')->attr('value'));
    }

    public function testDatabaseRejectsOutOfRangeCompatibilityPreferences(): void
    {
        self::createClient();
        $owner = $this->account();
        foreach (['attente_max_aller' => 14, 'attente_max_retour' => 241] as $column => $value) {
            try {
                $this->database->update('utilisateur', [$column => $value], ['id' => $owner->getId()]);
                self::fail('Database constraint must reject invalid tolerance.');
            } catch (\Doctrine\DBAL\Exception\DriverException) {
                self::assertSame(
                    240,
                    (int) $this->database->fetchOne('SELECT ' . $column . ' FROM utilisateur WHERE id = ?', [
                        $owner->getId(),
                    ]),
                );
            }
        }
    }

    public function testEmailDeliveryFailuresPreserveThePreviousRequestAndLeaveNoNewToken(): void
    {
        self::createClient();
        $user = $this->account();
        $token = '';
        $working = $this->emailProfile(function (Email $mail) use (&$token): void {
            preg_match('~/compte/confirmer-email/([a-f0-9]{64})~', $mail->getTextBody(), $match);
            $token = $match[1];
        });
        foreach ([false, true] as $existing) {
            if ($existing) {
                $working->requestEmail($user->getId(), 'profil-secret-12345', 'first@example.invalid');
            }
            $before = $this->database->fetchAssociative('SELECT * FROM changement_email WHERE utilisateur_id = ?', [
                $user->getId(),
            ]);
            $failing = $this->emailProfile(static function (): never {
                throw new \Symfony\Component\Mailer\Exception\UnexpectedResponseException('SMTP rejection', 550);
            });
            try {
                $failing->requestEmail($user->getId(), 'profil-secret-12345', 'failed@example.invalid');
                self::fail('A rejected delivery must be reported.');
            } catch (\DomainException $error) {
                self::assertStringContainsString('n’a pas pu être envoyé', $error->getMessage());
            }
            self::assertSame(
                $before,
                $this->database->fetchAssociative('SELECT * FROM changement_email WHERE utilisateur_id = ?', [
                    $user->getId(),
                ]),
            );
            self::assertFalse(
                $this->database->fetchOne('SELECT jeton_hash FROM changement_email_envoi WHERE utilisateur_id = ?', [
                    $user->getId(),
                ]),
            );
        }
        self::assertTrue($working->confirmEmail($user->getId(), $token));
        self::assertSame(
            'first@example.invalid',
            $this->database->fetchOne('SELECT email FROM utilisateur WHERE id = ?', [$user->getId()]),
        );
    }

    public function testEmailChangeLinkIsCommittedBeforeTransportReturns(): void
    {
        self::createClient();
        $user = $this->account();
        $profile = $this->emailProfile(static function (): never {
            self::fail('Confirmation must not send mail.');
        });
        $token = '';
        $request = $this->emailProfile(function (Email $mail) use ($user, $profile, &$token): void {
            preg_match('~/compte/confirmer-email/([a-f0-9]{64})~', $mail->getTextBody(), $match);
            $token = $match[1];
            $observer = DriverManager::getConnection($this->database->getParams());
            try {
                self::assertSame(
                    hash('sha256', $token),
                    $observer->fetchOne('SELECT jeton_hash FROM changement_email_envoi WHERE utilisateur_id = ?', [
                        $user->getId(),
                    ]),
                );
            } finally {
                $observer->close();
            }
            self::assertTrue($profile->confirmEmail($user->getId(), $token));
        });
        $request->requestEmail($user->getId(), 'profil-secret-12345', 'fast-confirm@example.invalid');
        self::assertNotSame('', $token);
        self::assertFalse($profile->confirmEmail($user->getId(), $token));
    }

    public function testLostSmtpReplyPreservesBothEmailChangeLinks(): void
    {
        self::createClient();
        $user = $this->account();
        $tokens = [];
        $profile = $this->emailProfile(static function (Email $mail) use (&$tokens): void {
            preg_match('~/compte/confirmer-email/([a-f0-9]{64})~', $mail->getTextBody(), $match);
            $tokens[] = $match[1];
            if (count($tokens) === 2) {
                throw new \Symfony\Component\Mailer\Exception\TransportException('Lost SMTP reply');
            }
        });
        $profile->requestEmail($user->getId(), 'profil-secret-12345', 'older@example.invalid');
        try {
            $profile->requestEmail($user->getId(), 'profil-secret-12345', 'uncertain@example.invalid');
            self::fail('An uncertain delivery must be reported.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('n’a pas pu être confirmé', $error->getMessage());
        }
        self::assertSame(
            hash('sha256', $tokens[0]),
            $this->database->fetchOne('SELECT jeton_hash FROM changement_email WHERE utilisateur_id = ?', [
                $user->getId(),
            ]),
        );
        self::assertTrue($profile->confirmEmail($user->getId(), $tokens[1]));
        self::assertFalse($profile->confirmEmail($user->getId(), $tokens[0]));
    }

    public function testEmailChangeCanBeConfirmedAfterThePromotionWaitsForALock(): void
    {
        self::createClient();
        $user = $this->account();
        $locker = DriverManager::getConnection($this->database->getParams());
        $timeout = (int) $this->database->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        $tokens = [];
        $profile = $this->emailProfile(static function (Email $mail) use ($locker, $user, &$tokens): void {
            preg_match('~/compte/confirmer-email/([a-f0-9]{64})~', $mail->getTextBody(), $match);
            $tokens[] = $match[1];
            $locker->beginTransaction();
            $locker->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$user->getId()]);
        });
        try {
            self::assertStringEndsWith('_test', (string) $locker->fetchOne('SELECT DATABASE()'));
            $this->database->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
            try {
                $profile->requestEmail($user->getId(), 'profil-secret-12345', 'lock@example.invalid');
                self::fail('Le verrou doit empêcher la promotion de la demande.');
            } catch (\DomainException $error) {
                self::assertStringContainsString('remis au service d’envoi', $error->getMessage());
                self::assertInstanceOf(LockWaitTimeoutException::class, $error->getPrevious());
            }
            $locker->rollBack();
            self::assertCount(1, $tokens);
            self::assertTrue($profile->confirmEmail($user->getId(), $tokens[0]));
            self::assertFalse($profile->confirmEmail($user->getId(), $tokens[0]));
            self::assertCount(1, $tokens);
        } finally {
            $locker->close();
            $this->database->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . $timeout);
        }
    }

    public function testSuccessfulEmailDeliveryReplacesOnlyThePreviousLink(): void
    {
        self::createClient();
        $user = $this->account();
        $tokens = [];
        $profile = $this->emailProfile(function (Email $mail) use (&$tokens): void {
            preg_match('~/compte/confirmer-email/([a-f0-9]{64})~', $mail->getTextBody(), $match);
            $tokens[] = $match[1];
        });
        $profile->requestEmail($user->getId(), 'profil-secret-12345', 'old@example.invalid');
        $profile->requestEmail($user->getId(), 'profil-secret-12345', 'new@example.invalid');
        self::assertFalse($profile->confirmEmail($user->getId(), $tokens[0]));
        self::assertTrue($profile->confirmEmail($user->getId(), $tokens[1]));
        self::assertFalse($profile->confirmEmail($user->getId(), $tokens[1]));
        self::assertSame(
            'new@example.invalid',
            $this->database->fetchOne('SELECT email FROM utilisateur WHERE id = ?', [$user->getId()]),
        );
    }

    public function testEmailDeliveryCannotOverwriteAConcurrentRequestOrResurrectAConsumedLink(): void
    {
        self::createClient();
        foreach (['replace', 'consume'] as $action) {
            foreach ([false, true] as $failure) {
                $user = $this->account();
                $token = '';
                $working = $this->emailProfile(function (Email $mail) use (&$token): void {
                    preg_match('~/compte/confirmer-email/([a-f0-9]{64})~', $mail->getTextBody(), $match);
                    $token = $match[1];
                });
                $working->requestEmail($user->getId(), 'profil-secret-12345', 'initial@example.invalid');
                $oldToken = $token;
                $concurrent = $this->emailProfile(function () use (
                    $user,
                    $working,
                    $oldToken,
                    $action,
                    $failure,
                ): void {
                    if ($action === 'replace') {
                        $working->requestEmail($user->getId(), 'profil-secret-12345', 'latest@example.invalid');
                    } else {
                        self::assertTrue($working->confirmEmail($user->getId(), $oldToken));
                    }
                    if ($failure) {
                        throw new \RuntimeException('Delivery failure after concurrent action');
                    }
                });
                try {
                    $concurrent->requestEmail($user->getId(), 'profil-secret-12345', 'stale@example.invalid');
                    self::fail('An obsolete or failed delivery must be rejected.');
                } catch (\DomainException $error) {
                    self::assertStringContainsString(
                        $failure ? 'n’a pas pu être confirmé' : 'a changé',
                        $error->getMessage(),
                    );
                }
                self::assertFalse($working->confirmEmail($user->getId(), $oldToken));
                if ($action === 'replace') {
                    self::assertTrue($working->confirmEmail($user->getId(), $token));
                } else {
                    self::assertFalse(
                        $this->database->fetchOne(
                            'SELECT utilisateur_id FROM changement_email WHERE utilisateur_id = ?',
                            [$user->getId()],
                        ),
                    );
                }
                // Chaque scénario libère l'adresse pour le suivant.
                $this->database->delete('utilisateur', ['id' => $user->getId()]);
            }
        }
    }

    public function testPasswordChangeRevokesBothStatesOfEmailChangeLinks(): void
    {
        self::createClient();
        $user = $this->account();
        $previousToken = '';
        $working = $this->emailProfile(function (Email $mail) use (&$previousToken): void {
            preg_match('~/compte/confirmer-email/([a-f0-9]{64})~', $mail->getTextBody(), $match);
            $previousToken = $match[1];
        });
        $working->requestEmail($user->getId(), 'profil-secret-12345', 'previous@example.invalid');
        $deliveredToken = '';
        $concurrent = $this->emailProfile(function (Email $mail) use ($working, $user, &$deliveredToken): void {
            preg_match('~/compte/confirmer-email/([a-f0-9]{64})~', $mail->getTextBody(), $match);
            $deliveredToken = $match[1];
            $working->changePassword($user->getId(), 'profil-secret-12345', 'new-secret-password-12345');
        });
        try {
            $concurrent->requestEmail($user->getId(), 'profil-secret-12345', 'stale@example.invalid');
            self::fail('A password change during delivery must reject the obsolete request.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('a changé', $error->getMessage());
        }
        foreach (['changement_email', 'changement_email_envoi'] as $table) {
            self::assertFalse(
                $this->database->fetchOne('SELECT utilisateur_id FROM ' . $table . ' WHERE utilisateur_id = ?', [
                    $user->getId(),
                ]),
                $table,
            );
        }
        self::assertNotSame('', $deliveredToken);
        self::assertNotSame('', $previousToken);
        self::assertFalse($working->confirmEmail($user->getId(), $deliveredToken));
        self::assertFalse($working->confirmEmail($user->getId(), $previousToken));
        self::assertSame(
            $user->getUserIdentifier(),
            $this->database->fetchOne('SELECT email FROM utilisateur WHERE id = ?', [$user->getId()]),
        );
    }

    public function testIndependentEmailRequestsSerializeTheirFinalSnapshotValidation(): void
    {
        self::createClient();
        $user = $this->account();
        $directory = sys_get_temp_dir() . '/unishare-email-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory));
        $processes = [];
        $wait = static function (string $stage) use ($directory, &$processes): void {
            $deadline = microtime(true) + 10;
            while (!is_file($directory . '/' . $stage)) {
                foreach ($processes as $process) {
                    $process->checkTimeout();
                    if (!$process->isRunning()) {
                        self::fail('Worker stopped before ' . $stage . ': ' . $process->getErrorOutput());
                    }
                }
                if (microtime(true) >= $deadline) {
                    self::fail('Timed out waiting for worker stage: ' . $stage);
                }
                usleep(10000);
            }
        };
        try {
            foreach (['first', 'second'] as $name) {
                $process = new \Symfony\Component\Process\Process(
                    [
                        PHP_BINARY,
                        __DIR__ . '/EmailRequestWorker.php',
                        $directory,
                        $name,
                        (string) $user->getId(),
                        $name . '-' . bin2hex(random_bytes(8)) . '@example.invalid',
                    ],
                    dirname(__DIR__, 3),
                    ['APP_ENV' => 'test', 'APP_DEBUG' => '0', 'MAILER_DSN' => 'null://null'],
                    null,
                    20,
                );
                $processes[$name] = $process;
                $process->start();
            }
            $wait('first.smtp');
            $wait('second.smtp');
            self::assertNotSame(
                file_get_contents($directory . '/first.connection'),
                file_get_contents($directory . '/second.connection'),
            );
            touch($directory . '/release-first-smtp');
            $wait('first.read');
            touch($directory . '/release-second-smtp');
            $wait('second.enter');
            // Le premier garde le snapshot verrouillé pendant que le second tente sa validation finale.
            $until = microtime(true) + 0.3;
            while (microtime(true) < $until) {
                self::assertFileDoesNotExist(
                    $directory . '/second.read',
                    'The second snapshot read must wait for the first transaction.',
                );
                $processes['second']->checkTimeout();
                self::assertTrue($processes['second']->isRunning(), $processes['second']->getErrorOutput());
                usleep(10000);
            }
            touch($directory . '/release-first');
            foreach ($processes as $process) {
                $process->wait();
                self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
            }
            self::assertSame('success', file_get_contents($directory . '/first.result'));
            self::assertSame(
                'Le compte ou la demande a changé. Réessayez.',
                file_get_contents($directory . '/second.result'),
            );
            $profile = $this->emailProfile(static function (): void {
                self::fail('Confirmation must not send mail.');
            });
            self::assertFalse($profile->confirmEmail($user->getId(), file_get_contents($directory . '/second.smtp')));
            self::assertTrue($profile->confirmEmail($user->getId(), file_get_contents($directory . '/first.smtp')));
            self::assertFalse($profile->confirmEmail($user->getId(), file_get_contents($directory . '/first.smtp')));
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }
            foreach (glob($directory . '/*') as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }

    private function withLockedAccount(int $id, callable $check): void
    {
        $this->withCompetingTransaction(
            static fn(Connection $locker) => $locker->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [
                $id,
            ]),
            $check,
        );
    }

    private function withCompetingTransaction(callable $lock, callable $check): void
    {
        $locker = DriverManager::getConnection($this->database->getParams());
        self::assertStringEndsWith('_test', (string) $locker->fetchOne('SELECT DATABASE()'));
        $originalTimeout = (int) $this->database->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        $this->database->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $locker->beginTransaction();
            $lock($locker);
            $check();
        } finally {
            $locker->close();
            $this->database->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . $originalTimeout);
        }
    }

    private function pendingEmailUrl(int $id, string $address): string
    {
        $token = bin2hex(random_bytes(32));
        $this->database->insert('changement_email', [
            'utilisateur_id' => $id,
            'nouvelle_adresse' => $address,
            'jeton_hash' => hash('sha256', $token),
            'expire_le' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);

        return '/compte/confirmer-email/' . $token;
    }

    private function emailProfile(callable $send): \App\Service\Security\AccountProfile
    {
        $services = self::getContainer();
        $transport = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $transport->method('send')->willReturnCallback(function (Email $mail) use ($send): void {
            self::assertFalse($this->database->isTransactionActive(), 'SMTP must run outside a SQL transaction.');
            $send($mail);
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
        return new \App\Service\Security\AccountProfile(
            new \App\Service\Persistence\OrmStore($services->get('doctrine')),
            new \Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory([
                User::class => ['algorithm' => 'bcrypt', 'cost' => 4],
            ]),
            $mailer,
            $services->get(\App\Service\Admin\AdminSettings::class),
        );
    }

    private function account(): User
    {
        $this->database = self::getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $this->database->fetchOne('SELECT DATABASE()'));
        $email = bin2hex(random_bytes(8)) . '@example.invalid';
        $hash = password_hash('profil-secret-12345', PASSWORD_DEFAULT);
        $now = gmdate('Y-m-d H:i:s');
        $this->database->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Camille',
            'nom' => 'Test',
            'ade_identifiant' => 'HAG-123',
            'mot_de_passe_hash' => $hash,
            'role' => 'ROLE_ENSEIGNANT',
            'email_verifie_le' => $now,
            'approuve_le' => $now,
            'cree_le' => $now,
        ]);
        $id = (int) $this->database->lastInsertId();
        $this->ids[] = $id;

        return new User($id, $email, 'Camille Test', 'ROLE_ENSEIGNANT', $hash);
    }
}

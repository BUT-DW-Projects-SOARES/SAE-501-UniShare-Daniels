<?php

namespace App\Tests\Functional\Account;

use App\Service\Admin\AdminUserService;
use App\Service\Security\AccountProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\Events;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

trait AccountProfileTrait
{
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
        self::assertResponseHeaderSame('Content-Security-Policy', "default-src 'none'");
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
}

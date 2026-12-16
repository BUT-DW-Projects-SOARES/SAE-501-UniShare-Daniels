<?php

namespace App\Tests\Functional\Account;

use App\Service\Admin\AdminUserService;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

trait AccountSuspensionTrait
{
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
}

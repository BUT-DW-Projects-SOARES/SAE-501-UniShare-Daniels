<?php

namespace App\Tests\Functional\Account;

use App\Service\Security\AccountProfile;
use Doctrine\ORM\Events;
use Symfony\Component\Mime\Email;

trait AccountPasswordTrait
{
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
}

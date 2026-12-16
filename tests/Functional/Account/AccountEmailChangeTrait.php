<?php

namespace App\Tests\Functional\Account;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Email;

trait AccountEmailChangeTrait
{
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
}

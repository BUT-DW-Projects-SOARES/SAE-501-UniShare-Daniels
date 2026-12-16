<?php

namespace App\Tests\Functional\Security;

use App\Kernel;
use App\Service\Persistence\OrmStore;
use App\Service\Security\AccountTokenFinalization;
use App\Service\Security\PasswordReset;
use App\Service\Security\RegistrationService;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mime\Email;

trait TokenConsumptionAndReplacementTrait
{
    #[DataProvider('tokenTypes')]
    public function testConsumptionSeesSuccessConfirmedAfterItsTransactionSnapshot(bool $reset): void
    {
        [, $id] = $this->createUser($reset);
        $type = $reset ? 'reinitialisation' : 'validation_email';
        [$old] = $this->createToken($id, $type);
        [$new, $newId] = $this->createToken($id, $type);
        $db = $this->orm->connection();
        $worker = new AccountTokenFinalization($this->orm);
        $worker->enqueue($db, $newId, $db->fetchOne('SELECT expire_le FROM jeton_compte WHERE id = ?', [$newId]));
        $sender = DriverManager::getConnection($db->getParams());
        $db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->beginTransaction();
        try {
            self::assertNull($db->fetchOne('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ?', [$newId]));
            $sender->executeStatement(
                'UPDATE jeton_finalisation SET envoye = 1, disponible_le = UTC_TIMESTAMP() WHERE jeton_id = ?',
                [$newId],
            );
            self::assertNull($db->fetchOne('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ?', [$newId]));
            self::assertFalse($this->consume($reset, $old));
            self::assertTrue($this->consume($reset, $new));
            self::assertFalse($this->consume($reset, $new));
        } finally {
            $db->rollBack();
            $sender->close();
        }
    }

    public static function replacementStates(): iterable
    {
        foreach (self::tokenTypes() as $type => [$reset]) {
            foreach (['valide', 'expiré', 'consommé'] as $state) {
                yield "$type, remplacement $state" => [$reset, $state];
            }
        }
    }

    #[DataProvider('replacementStates')]
    public function testConfirmedRotationRequiresAUsableReplacementAndStaysInScope(bool $reset, string $state): void
    {
        [, $id] = $this->createUser($reset);
        [, $otherId] = $this->createUser($reset);
        $type = $reset ? 'reinitialisation' : 'validation_email';
        $otherType = $reset ? 'validation_email' : 'reinitialisation';
        [$old, $oldId] = $this->createToken($id, $type);
        [, $otherUserToken] = $this->createToken($otherId, $type);
        [, $otherTypeToken] = $this->createToken($id, $otherType);
        [$new, $replacement] = $this->createToken($id, $type);
        $db = $this->orm->connection();
        if ($state === 'expiré') {
            $db->update('jeton_compte', ['expire_le' => '2000-01-01 00:00:00'], ['id' => $replacement]);
        } elseif ($state === 'consommé') {
            $db->update('jeton_compte', ['utilise_le' => '2000-01-01 00:00:00'], ['id' => $replacement]);
        }
        $db->insert('jeton_finalisation', [
            'jeton_id' => $replacement,
            'envoye' => 1,
            'disponible_le' => '2000-01-01 00:00:00',
        ]);
        foreach ([$otherUserToken, $otherTypeToken] as $unrelated) {
            $db->insert('jeton_finalisation', [
                'jeton_id' => $unrelated,
                'envoye' => 1,
                'disponible_le' => '2099-01-01 00:00:00',
            ]);
        }

        $this->assertCanConsumeWithoutChangingTokens($state !== 'valide', $reset, $old);
        $worker = new AccountTokenFinalization($this->orm);
        self::assertSame(['processed' => 1, 'deferred' => 0], $worker->run());
        self::assertNull($db->fetchOne('SELECT utilise_le FROM jeton_compte WHERE id = ?', [$otherUserToken]));
        self::assertNull($db->fetchOne('SELECT utilise_le FROM jeton_compte WHERE id = ?', [$otherTypeToken]));
        self::assertSame(
            $state === 'valide',
            $db->fetchOne('SELECT utilise_le FROM jeton_compte WHERE id = ?', [$oldId]) !== null,
        );
        self::assertTrue($this->consume($reset, $state === 'valide' ? $new : $old));
        foreach ([$otherUserToken, $otherTypeToken] as $unrelated) {
            self::assertNull($db->fetchOne('SELECT utilise_le FROM jeton_compte WHERE id = ?', [$unrelated]));
            self::assertSame(
                1,
                (int) $db->fetchOne('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ?', [$unrelated]),
            );
        }
        self::assertFalse($db->fetchOne('SELECT jeton_id FROM jeton_finalisation WHERE jeton_id = ?', [$replacement]));
    }

    public function testValidationResendKeepsInitialExpiryAndOldLinkWhenSmtpFails(): void
    {
        $email = $this->emails[] = bin2hex(random_bytes(8)) . '@example.invalid';
        $this->registration->register($email, 'Camille', 'Test', 'HAG-1', 'registration-password');
        $id = $this->orm->one('utilisateur', ['email' => $email])['id'];
        $first = $this->token('validation');
        $expiry = (string) $this->orm->connection()->fetchOne('SELECT UTC_TIMESTAMP() + INTERVAL 2 DAY');
        $this->orm->update('jeton_compte', ['expire_le' => $expiry], ['utilisateur_id' => $id]);
        $this->orm->insert('jeton_compte', [
            'utilisateur_id' => $id,
            'type' => 'validation_email',
            'jeton_hash' => bin2hex(random_bytes(32)),
            'expire_le' => '2000-01-01 00:00:00',
        ]);
        $this->fail = true;
        $this->registration->resend($email);
        $tokens = $this->orm->rows('jeton_compte', ['utilisateur_id' => $id]);
        self::assertCount(2, $tokens);
        self::assertNull($tokens[0]['utilise_le']);
        self::assertSame(hash('sha256', $first), $tokens[0]['jeton_hash']);
        $this->fail = false;
        $deliveryStarted = null;
        $this->duringSend = function () use (&$deliveryStarted): void {
            $deliveryStarted = $this->orm->connection()->fetchOne('SELECT UTC_TIMESTAMP()');
            $this->orm->connection()->fetchOne('SELECT SLEEP(1.05)');
        };
        $this->registration->resend($email);
        self::assertGreaterThan(
            $deliveryStarted,
            $this->orm->one('jeton_compte', ['jeton_hash' => hash('sha256', $first)])['utilise_le'],
        );
        self::assertCount(2, $this->messages);
        $next = $this->token('validation');
        self::assertNotSame($first, $next);
        self::assertFalse($this->registration->verify($first, 'new-registration-password'));
        foreach ($this->orm->rows('jeton_compte', ['utilisateur_id' => $id]) as $token) {
            if ($token['expire_le'] !== '2000-01-01 00:00:00') {
                self::assertSame($expiry, $token['expire_le']);
            }
        }
        $this->registration->resend($email);
        self::assertCount(2, $this->messages);
        self::assertTrue($this->registration->verify($next, 'new-registration-password'));
        self::assertFalse($this->registration->verify($next, 'new-registration-password'));
    }

    public function testNewPasswordResetInvalidatesPreviousLinksAndFailedSmtpCanBeRetried(): void
    {
        $email = $this->emails[] = bin2hex(random_bytes(8)) . '@example.invalid';
        $user = $this->orm->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Camille',
            'nom' => 'Test',
            'role' => 'ROLE_ENSEIGNANT',
            'mot_de_passe_hash' => 'fixture',
            'cree_le' => '2020-01-01 00:00:00',
            'email_verifie_le' => '2020-01-01 00:00:00',
            'approuve_le' => '2020-01-01 00:00:00',
        ]);
        self::assertTrue($this->reset->requestForEmail($email));
        $old = $this->token('reset-mot-de-passe');
        $this->orm->update(
            'jeton_compte',
            ['expire_le' => (string) $this->orm->connection()->fetchOne('SELECT UTC_TIMESTAMP() + INTERVAL 30 MINUTE')],
            ['utilisateur_id' => $user->getId()],
        );
        $this->fail = true;
        self::assertFalse($this->reset->requestForEmail($email));
        $oldRow = $this->orm->one('jeton_compte', ['jeton_hash' => hash('sha256', $old)]);
        self::assertNull($oldRow['utilise_le']);
        self::assertCount(1, $this->orm->rows('jeton_compte', ['utilisateur_id' => $user->getId()]));
        $this->fail = false;
        self::assertTrue($this->reset->requestForEmail($email));
        $next = $this->token('reset-mot-de-passe');
        self::assertFalse($this->reset->reset($old, 'new-password-after-reset'));
        self::assertTrue($this->reset->reset($next, 'new-password-after-reset'));
        self::assertFalse($this->reset->reset($next, 'new-password-after-reset'));
        $this->fail = true;
        self::assertFalse($this->reset->requestForEmail($email));
        self::assertSame(2, count($this->messages));
        $this->fail = false;
        self::assertTrue($this->reset->requestForEmail($email));
        self::assertCount(3, $this->messages);
    }

    public function testPasswordRecoveryRevokesBothStatesOfEmailChangeLinks(): void
    {
        $email = $this->emails[] = bin2hex(random_bytes(8)) . '@example.invalid';
        $user = $this->orm->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Camille',
            'nom' => 'Test',
            'role' => 'ROLE_ENSEIGNANT',
            'mot_de_passe_hash' => 'fixture',
            'cree_le' => '2020-01-01 00:00:00',
            'email_verifie_le' => '2020-01-01 00:00:00',
            'approuve_le' => '2020-01-01 00:00:00',
        ]);
        $db = $this->orm->connection();
        $tables = ['changement_email', 'changement_email_envoi'];
        foreach ($tables as $table) {
            $db->insert($table, [
                'utilisateur_id' => $user->getId(),
                'nouvelle_adresse' => $table . '@example.invalid',
                'jeton_hash' => bin2hex(random_bytes(32)),
                'expire_le' => $db->fetchOne('SELECT UTC_TIMESTAMP() + INTERVAL 1 HOUR'),
            ]);
        }

        self::assertTrue($this->reset->requestForEmail($email));
        self::assertTrue($this->reset->reset($this->token('reset-mot-de-passe'), 'new-password-after-recovery'));
        foreach ($tables as $table) {
            self::assertSame(
                0,
                (int) $db->fetchOne('SELECT COUNT(*) FROM ' . $table . ' WHERE utilisateur_id = ?', [$user->getId()]),
                $table,
            );
        }
    }

    public function testResendIsCommittedAndDoesNotBlockVerificationOrCompetingRequestsDuringSmtp(): void
    {
        $email = $this->emails[] = bin2hex(random_bytes(8)) . '@example.invalid';
        $this->registration->register($email, 'Camille', 'Test', 'HAG-1', 'registration-password');
        $old = $this->token('validation');
        $other = new Kernel('test', false);
        $other->boot();
        try {
            $store = new OrmStore($other->getContainer()->get('doctrine'));
            $registration = new RegistrationService(
                $store,
                $this->hashers,
                $this->mailer,
                $this->settings,
                new AccountTokenFinalization($store),
            );
            $this->duringSend = function (Email $message) use ($email, $old, $store, $registration): void {
                self::assertFalse($this->orm->connection()->isTransactionActive());
                preg_match('~/validation/([a-f0-9]{64})~', $message->getTextBody(), $matches);
                self::assertNotNull($store->one('jeton_compte', ['jeton_hash' => hash('sha256', $matches[1])]));
                $registration->resend($email);
                self::assertCount(2, $this->messages);
                $store->connection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
                self::assertTrue($registration->verify($old, 'new-registration-password'));
            };
            $this->registration->resend($email);
            self::assertNotNull($store->one('utilisateur', ['email' => $email])['email_verifie_le']);
        } finally {
            $other->shutdown();
        }
    }

    public function testConcurrentResetRequestCannotReplaceTheTokenBeingDelivered(): void
    {
        $email = $this->emails[] = bin2hex(random_bytes(8)) . '@example.invalid';
        $this->orm->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Camille',
            'nom' => 'Test',
            'role' => 'ROLE_ENSEIGNANT',
            'mot_de_passe_hash' => 'fixture',
            'cree_le' => '2020-01-01 00:00:00',
            'email_verifie_le' => '2020-01-01 00:00:00',
            'approuve_le' => '2020-01-01 00:00:00',
        ]);
        $other = new Kernel('test', false);
        $other->boot();
        try {
            $store = new OrmStore($other->getContainer()->get('doctrine'));
            $reset = new PasswordReset(
                $store,
                $this->mailer,
                $this->hashers,
                $this->settings,
                new AccountTokenFinalization($store),
            );
            $this->duringSend = function (Email $message) use ($email, $store, $reset): void {
                self::assertFalse($this->orm->connection()->isTransactionActive());
                preg_match('~/reset-mot-de-passe/([a-f0-9]{64})~', $message->getTextBody(), $matches);
                self::assertNotNull($store->one('jeton_compte', ['jeton_hash' => hash('sha256', $matches[1])]));
                $store
                    ->connection()
                    ->executeStatement(
                        'UPDATE jeton_compte SET expire_le = UTC_TIMESTAMP() + INTERVAL 30 MINUTE WHERE jeton_hash = ?',
                        [hash('sha256', $matches[1])],
                    );
                self::assertFalse($reset->requestForEmail($email));
            };
            self::assertTrue($this->reset->requestForEmail($email));
            self::assertCount(1, $this->messages);
            self::assertTrue($reset->reset($this->token('reset-mot-de-passe'), 'new-password-after-reset'));
        } finally {
            $other->shutdown();
        }
    }

    public function testResetFailureLeavesThePreviouslyDeliveredLinkUsable(): void
    {
        $email = $this->emails[] = bin2hex(random_bytes(8)) . '@example.invalid';
        $user = $this->orm->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Camille',
            'nom' => 'Test',
            'role' => 'ROLE_ENSEIGNANT',
            'mot_de_passe_hash' => 'fixture',
            'cree_le' => '2020-01-01 00:00:00',
            'email_verifie_le' => '2020-01-01 00:00:00',
            'approuve_le' => '2020-01-01 00:00:00',
        ]);
        self::assertTrue($this->reset->requestForEmail($email));
        $old = $this->token('reset-mot-de-passe');
        $this->orm
            ->connection()
            ->executeStatement(
                'UPDATE jeton_compte SET expire_le = UTC_TIMESTAMP() + INTERVAL 30 MINUTE WHERE utilisateur_id = ?',
                [$user->getId()],
            );
        $this->fail = true;
        self::assertFalse($this->reset->requestForEmail($email));
        self::assertTrue($this->reset->reset($old, 'new-password-after-reset'));
        self::assertFalse($this->reset->reset($old, 'new-password-after-reset'));
    }
}

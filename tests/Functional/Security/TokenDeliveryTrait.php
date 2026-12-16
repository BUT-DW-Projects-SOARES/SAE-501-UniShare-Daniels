<?php

namespace App\Tests\Functional\Security;

use App\Service\Admin\AdminSettings;
use App\Service\Notification\ConfigurableMailerTransport;
use App\Service\Notification\UniShareMailer;
use App\Service\Security\AccountTokenFinalization;
use App\Service\Security\PasswordReset;
use App\Service\Security\RegistrationService;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;

trait TokenDeliveryTrait
{
    public static function passwordResetOutcomes(): iterable
    {
        yield 'échec SQL' => [0, null, true, true];
        yield 'échec dans le reçu' => [null, '0', true, true];
        yield 'succès SQL prioritaire' => [1, '0', true, false];
        yield 'succès dans le reçu' => [null, '1', true, false];
        yield 'résultat indéterminé' => [null, null, true, false];
        yield 'jeton ancien sans tâche ni reçu' => [null, null, false, false];
        yield 'jeton sans tâche avec reçu orphelin' => [null, '0', false, false];
    }

    #[DataProvider('passwordResetOutcomes')]
    public function testResetCooldownCountsOnlyRecentTokensWithoutAConfirmedFailure(
        ?int $result,
        ?string $receipt,
        bool $hasJob,
        bool $canRetry,
    ): void {
        [$email, $id] = $this->createUser(true);
        [$failedToken, $tokenId] = $this->createToken($id, 'reinitialisation');
        $db = $this->orm->connection();
        $db->executeStatement('UPDATE jeton_compte SET expire_le = UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE id = ?', [
            $tokenId,
        ]);
        if ($hasJob) {
            $db->insert('jeton_finalisation', [
                'jeton_id' => $tokenId,
                'envoye' => $result,
                'disponible_le' => '2000-01-01 00:00:00',
            ]);
        }
        $directory = sys_get_temp_dir() . '/unishare-cooldown-' . bin2hex(random_bytes(8));
        $filesystem = new Filesystem();
        try {
            if ($receipt !== null) {
                $filesystem->dumpFile($directory . '/' . $tokenId . '.result', $receipt);
            }
            $reset = new PasswordReset(
                $this->orm,
                $this->mailer,
                $this->hashers,
                $this->settings,
                new AccountTokenFinalization($this->orm, receiptDirectory: $directory),
            );
            if ($canRetry) {
                self::assertFalse($reset->reset($failedToken, 'new-password-after-reset'));
                self::assertSame($tokenId, $db->fetchOne('SELECT id FROM jeton_compte WHERE id = ?', [$tokenId]));
            }
            self::assertSame($canRetry, $reset->requestForEmail($email));
            self::assertCount((int) $canRetry, $this->messages);
        } finally {
            $filesystem->remove($directory);
        }
    }

    public function testResetSeesFailedReceiptTransferredAfterCooldownSnapshot(): void
    {
        [$email, $id] = $this->createUser(true);
        [, $tokenId] = $this->createToken($id, 'reinitialisation');
        $db = $this->orm->connection();
        $expiry = $db->fetchOne('SELECT UTC_TIMESTAMP() + INTERVAL 1 HOUR');
        $db->update('jeton_compte', ['expire_le' => $expiry], ['id' => $tokenId]);
        $directory = sys_get_temp_dir() . '/unishare-cooldown-' . bin2hex(random_bytes(8));
        $receipt = $directory . '/' . $tokenId . '.result';
        $filesystem = new Filesystem();
        $worker = new AccountTokenFinalization($this->orm, receiptDirectory: $directory);
        $worker->enqueue($db, $tokenId, $expiry);
        $store = $this->storeWithFinalizationFailure();
        $reader = $store->connection();
        try {
            $filesystem->dumpFile($receipt, '0');
            $reader->executeStatement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $reader->afterResetSnapshot = static function (array $tokens) use ($db, $receipt, $tokenId, $worker): void {
                self::assertSame([['id' => $tokenId, 'jeton_id' => $tokenId, 'envoye' => null]], $tokens);
                $worker->run();
                self::assertSame(
                    0,
                    $db->fetchOne('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ?', [$tokenId]),
                );
                self::assertFileDoesNotExist($receipt);
            };
            $reset = new PasswordReset(
                $store,
                $this->mailer,
                $this->hashers,
                $this->settings,
                new AccountTokenFinalization($store, receiptDirectory: $directory),
            );

            self::assertTrue($reset->requestForEmail($email));
            self::assertCount(1, $this->messages);
        } finally {
            $reader->close();
            $filesystem->remove($directory);
        }
    }

    public function testResetBoundsTheLockedReadOfThePendingDelivery(): void
    {
        [$email, $id] = $this->createUser(true);
        [, $tokenId] = $this->createToken($id, 'reinitialisation');
        $db = $this->orm->connection();
        $locker = DriverManager::getConnection($db->getParams());
        self::assertStringEndsWith('_test', (string) $locker->fetchOne('SELECT DATABASE()'));
        $originalTimeout = (int) $db->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        $timeout = 10;
        try {
            $expiry = $db->fetchOne('SELECT UTC_TIMESTAMP() + INTERVAL 1 HOUR');
            $db->update('jeton_compte', ['expire_le' => $expiry], ['id' => $tokenId]);
            (new AccountTokenFinalization($this->orm))->enqueue($db, $tokenId, $expiry);
            $db->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . $timeout);
            $locker->beginTransaction();
            self::assertSame(
                $tokenId,
                $locker->fetchOne('SELECT jeton_id FROM jeton_finalisation WHERE jeton_id = ? FOR UPDATE', [$tokenId]),
            );
            $this->beforeMail = static fn() => self::fail('Le verrou doit interrompre la demande avant SMTP.');
            $started = hrtime(true);
            try {
                $this->reset->requestForEmail($email);
                self::fail('La lecture verrouillée doit signaler le conflit.');
            } catch (LockWaitTimeoutException) {
                self::assertLessThan(6_000_000_000, hrtime(true) - $started);
            }
            self::assertSame([], $this->messages);
            self::assertFalse($db->isTransactionActive());
            self::assertSame($timeout, (int) $db->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout'));
            self::assertSame(
                $id,
                $locker->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE NOWAIT', [$id]),
            );
            $locker->update('jeton_finalisation', ['envoye' => 0], ['jeton_id' => $tokenId]);
            $locker->commit();

            $this->beforeMail = null;
            self::assertTrue($this->reset->requestForUser($id));
            self::assertCount(1, $this->messages);
            self::assertSame($timeout, (int) $db->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout'));
        } finally {
            $locker->close();
            $db->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . $originalTimeout);
        }
    }

    public function testLateMailConfigurationFailureFinalizesPasswordResetWithoutSending(): void
    {
        [$email, $id] = $this->createUser(true);
        [$old, $oldId] = $this->createToken($id, 'reinitialisation');
        $store = $this->storeWithFinalizationFailure();
        $db = $store->connection();
        $replacement = null;
        $db->beforeSmtpSettings = static function () use ($db, $id, &$replacement): void {
            self::assertFalse($db->isTransactionActive());
            $replacement = $db->fetchOne(
                'SELECT f.jeton_id FROM jeton_finalisation f JOIN jeton_compte j ON j.id = f.jeton_id
                 WHERE j.utilisateur_id = ? AND f.envoye IS NULL',
                [$id],
            );
            self::assertIsInt($replacement);
        };
        try {
            $settings = new AdminSettings($store, 'null://null', 'sender@example.invalid', 'fixture-secret');
            $smtp = $this->createMock(TransportInterface::class);
            $smtp->expects(self::never())->method('send');
            $mailer = new UniShareMailer(
                new Mailer(new ConfigurableMailerTransport($smtp, $settings, new Transport([]))),
                new NullLogger(),
                $this->kernel->getContainer()->get('router'),
                new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates')),
                'sender@example.invalid',
                'null://null',
                'https://example.invalid',
                'test',
                $settings,
            );
            $reset = new PasswordReset(
                $store,
                $mailer,
                $this->hashers,
                $settings,
                new AccountTokenFinalization($store),
            );

            self::assertFalse($reset->requestForEmail($email));
            self::assertNotNull($replacement);
            self::assertSame(
                [$oldId],
                $db->fetchFirstColumn('SELECT id FROM jeton_compte WHERE utilisateur_id = ?', [$id]),
            );
            self::assertFalse(
                $db->fetchOne('SELECT jeton_id FROM jeton_finalisation WHERE jeton_id = ?', [$replacement]),
            );
            self::assertTrue($this->consume(true, $old));
        } finally {
            $db->close();
        }
    }

    #[DataProvider('tokenTypes')]
    public function testPreparationFailureRemovesTheReplacementAndKeepsThePreviousLink(bool $reset): void
    {
        [$email, $id] = $this->createUser($reset);
        [$old, $oldId] = $this->createToken($id, $reset ? 'reinitialisation' : 'validation_email');
        $transport = $this->createMock(MailerInterface::class);
        $transport->expects(self::never())->method('send');
        $mailer = new UniShareMailer(
            $transport,
            new NullLogger(),
            $this->kernel->getContainer()->get('router'),
            new Environment(new ArrayLoader()),
            'sender@example.invalid',
            'null://null',
            'https://example.invalid',
            'test',
            $this->settings,
        );
        $finalization = new AccountTokenFinalization($this->orm);
        if ($reset) {
            $service = new PasswordReset($this->orm, $mailer, $this->hashers, $this->settings, $finalization);
            self::assertFalse($service->requestForEmail($email));
        } else {
            $service = new RegistrationService($this->orm, $this->hashers, $mailer, $this->settings, $finalization);
            $service->resend($email);
        }
        $db = $this->orm->connection();
        self::assertSame(
            [$oldId],
            $db->fetchFirstColumn('SELECT id FROM jeton_compte WHERE utilisateur_id = ?', [$id]),
        );
        self::assertNull($db->fetchOne('SELECT utilise_le FROM jeton_compte WHERE id = ?', [$oldId]));
        self::assertTrue($this->consume($reset, $old));
    }

    #[DataProvider('tokenTypes')]
    public function testConfirmationFailureLeavesAnIntentionAndAllowsManualRetryAfterCooldown(bool $reset): void
    {
        [$email, $id] = $this->createUser($reset);
        $type = $reset ? 'reinitialisation' : 'validation_email';
        [$old] = $this->createToken($id, $type);
        $store = $this->storeWithFinalizationFailure();
        $db = $store->connection();
        $db->confirmationFailures = 3;
        $request = $reset
            ? (new PasswordReset(
                $store,
                $this->mailer,
                $this->hashers,
                $this->settings,
                new AccountTokenFinalization($store),
            ))->requestForEmail(...)
            : (new RegistrationService(
                $store,
                $this->hashers,
                $this->mailer,
                $this->settings,
                new AccountTokenFinalization($store),
            ))->resend(...);
        $inspection = $this->orm->connection();
        $queued = static fn() => $inspection->fetchAssociative(
            'SELECT f.jeton_id, f.envoye, f.disponible_le, f.cree_le, j.expire_le
             FROM jeton_finalisation f JOIN jeton_compte j ON j.id = f.jeton_id
             WHERE j.utilisateur_id = ? ORDER BY j.id DESC LIMIT 1',
            [$id],
        );
        $attempted = 0;
        $this->beforeMail = static function () use (&$attempted, $db, $queued): void {
            ++$attempted;
            self::assertFalse($db->isTransactionActive());
            $job = $queued();
            self::assertNull($job['envoye']);
            self::assertNotNull($job['cree_le']);
            self::assertSame($job['expire_le'], $job['disponible_le']);
            $db->armed = true;
        };
        try {
            $request($email);
            self::assertSame(3, $db->confirmationAttempts);
            self::assertSame(0, $db->finalizationAttempts);
            self::assertSame(1, $attempted);
            self::assertCount(1, $this->messages);
            $replacement = $this->token($reset ? 'reset-mot-de-passe' : 'validation');
            $job = $queued();
            self::assertNull($job['envoye']);
            $request($email);
            self::assertSame(1, $attempted);

            $worker = new AccountTokenFinalization($this->orm);
            self::assertSame(['processed' => 0, 'deferred' => 0], $worker->run());
            if ($reset) {
                $inspection->executeStatement(
                    'UPDATE jeton_compte SET expire_le = UTC_TIMESTAMP() + INTERVAL 30 MINUTE WHERE id = ?',
                    [$job['jeton_id']],
                );
                $inspection->executeStatement(
                    'UPDATE jeton_finalisation SET disponible_le = UTC_TIMESTAMP() + INTERVAL 30 MINUTE WHERE jeton_id = ?',
                    [$job['jeton_id']],
                );
            } else {
                $inspection->executeStatement(
                    'UPDATE jeton_finalisation SET cree_le = UTC_TIMESTAMP() - INTERVAL 2 HOUR WHERE jeton_id = ?',
                    [$job['jeton_id']],
                );
            }
            $db->armed = false;
            $this->fail = true;
            $request($email);
            self::assertSame(2, $attempted);
            self::assertSame($job['jeton_id'], $queued()['jeton_id']);
            self::assertNull($queued()['envoye']);
            $this->assertCanConsumeWithoutChangingTokens(true, $reset, $old);

            $inspection->executeStatement(
                'UPDATE jeton_finalisation SET disponible_le = UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE jeton_id = ?',
                [$job['jeton_id']],
            );
            self::assertSame(['processed' => 1, 'deferred' => 0], $worker->run());
            self::assertFalse($queued());
            self::assertTrue($this->consume($reset, $old));
            self::assertFalse($this->consume($reset, $replacement));
            self::assertSame(2, $attempted);
        } finally {
            $db->close();
        }
    }

    #[DataProvider('tokenTypes')]
    public function testLostSmtpReplyLeavesBothAccountLinksUsable(bool $reset): void
    {
        [$email, $id] = $this->createUser($reset);
        [$old] = $this->createToken($id, $reset ? 'reinitialisation' : 'validation_email');
        $this->duringSend = static function (): never {
            throw new TransportException('Connection closed while waiting for the reply');
        };
        if ($reset) {
            self::assertFalse($this->reset->requestForEmail($email));
        } else {
            $this->registration->resend($email);
        }

        $new = $this->token($reset ? 'reset-mot-de-passe' : 'validation');
        $job = $this->orm
            ->connection()
            ->fetchAssociative(
                'SELECT f.envoye FROM jeton_finalisation f JOIN jeton_compte j ON j.id = f.jeton_id WHERE j.jeton_hash = ?',
                [hash('sha256', $new)],
            );
        self::assertSame(['envoye' => null], $job);
        $this->assertCanConsumeWithoutChangingTokens(true, $reset, $old);
        self::assertTrue($this->consume($reset, $new));
        self::assertFalse($this->consume($reset, $old));
    }
}

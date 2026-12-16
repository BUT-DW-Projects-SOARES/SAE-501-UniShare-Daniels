<?php

namespace App\Tests\Functional\Security;

use App\Service\Security\AccountTokenFinalization;
use App\Service\Security\PasswordReset;
use App\Service\Security\RegistrationService;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\RetryableException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

trait TokenFinalizationTrait
{
    public static function mailFinalizationCases(): iterable
    {
        foreach ([1, 3] as $failures) {
            yield "validation envoyée, $failures échec(s)" => [false, true, $failures];
            yield "validation non envoyée, $failures échec(s)" => [false, false, $failures];
            yield "réinitialisation envoyée, $failures échec(s)" => [true, true, $failures];
            yield "réinitialisation non envoyée, $failures échec(s)" => [true, false, $failures];
        }
    }

    #[DataProvider('mailFinalizationCases')]
    public function testFinalizationRetriesWithoutSendingAnotherEmail(bool $reset, bool $delivered, int $failures): void
    {
        [$email, $id] = $this->createUser($reset);
        $type = $reset ? 'reinitialisation' : 'validation_email';
        [$old, $oldId] = $this->createToken($id, $type);
        $oldHash = hash('sha256', $old);

        $store = $this->storeWithFinalizationFailure();
        $db = $store->connection();
        $db->failures = $failures;
        $db->confirmationFailures = 1;
        $attempted = 0;
        $this->fail = !$delivered;
        $this->beforeMail = static function () use (&$attempted, $db): void {
            ++$attempted;
            self::assertFalse($db->isTransactionActive());
            $db->armed = true;
        };
        try {
            if ($reset) {
                $service = new PasswordReset(
                    $store,
                    $this->mailer,
                    $this->hashers,
                    $this->settings,
                    new AccountTokenFinalization($store),
                );
                self::assertSame($delivered, $service->requestForEmail($email));
            } else {
                $service = new RegistrationService(
                    $store,
                    $this->hashers,
                    $this->mailer,
                    $this->settings,
                    new AccountTokenFinalization($store),
                );
                $service->resend($email);
            }
            self::assertSame(1, $attempted);
            self::assertSame(2, $db->confirmationAttempts);
            self::assertSame($failures === 3 ? 3 : 2, $db->finalizationAttempts);
            $rows = static fn() => $db->fetchAllAssociative(
                'SELECT id, jeton_hash, utilise_le FROM jeton_compte WHERE utilisateur_id = ? AND type = ? ORDER BY id',
                [$id, $type],
            );
            $queue = static fn() => $db->fetchAssociative(
                'SELECT f.jeton_id, f.envoye FROM jeton_finalisation f JOIN jeton_compte j ON j.id = f.jeton_id WHERE j.utilisateur_id = ?',
                [$id],
            );

            if ($failures === 3) {
                $before = $rows();
                self::assertSame(1, $db->failuresAfterWrite);
                self::assertCount(2, $before);
                self::assertNull($before[0]['utilise_le']);
                self::assertNull($before[1]['utilise_le']);
                $jobId = (int) $before[1]['id'];
                self::assertSame(['jeton_id' => $jobId, 'envoye' => (int) $delivered], $queue());
                $this->assertCanConsumeWithoutChangingTokens(!$delivered, $reset, $old);

                if (!$reset && $delivered) {
                    $service->resend($email);
                    self::assertSame(1, $attempted);
                }

                $laterHash = bin2hex(random_bytes(32));
                $db->insert('jeton_compte', [
                    'utilisateur_id' => $id,
                    'type' => $type,
                    'jeton_hash' => $laterHash,
                    'expire_le' => gmdate('Y-m-d H:i:s', time() + 1800),
                ]);
                $db->update('jeton_finalisation', ['disponible_le' => '2000-01-01 00:00:00'], ['jeton_id' => $jobId]);
                $worker = new AccountTokenFinalization($this->orm);
                self::assertSame(['processed' => 1, 'deferred' => 0], $worker->run());
                self::assertSame(['processed' => 0, 'deferred' => 0], $worker->run());
                self::assertFalse(
                    $db->fetchOne('SELECT jeton_id FROM jeton_finalisation WHERE jeton_id = ?', [$jobId]),
                );
                $after = $rows();
                $later = array_pop($after);
                self::assertSame($laterHash, $later['jeton_hash']);
                self::assertNull($later['utilise_le']);
            } else {
                self::assertFalse($queue());
                $after = $rows();
            }

            self::assertSame(1, $attempted);
            self::assertSame($oldHash, $after[0]['jeton_hash']);
            self::assertSame($oldId, $after[0]['id']);
            if ($delivered) {
                self::assertCount(2, $after);
                self::assertNotNull($after[0]['utilise_le']);
                self::assertNull($after[1]['utilise_le']);
            } else {
                self::assertCount(1, $after);
                self::assertNull($after[0]['utilise_le']);
            }
        } finally {
            $db->close();
        }
    }

    #[DataProvider('tokenTypes')]
    public function testIntentWriteFailureRollsBackReplacementBeforeSmtp(bool $reset): void
    {
        [$email, $id] = $this->createUser($reset);
        $type = $reset ? 'reinitialisation' : 'validation_email';
        [, $old] = $this->createToken($id, $type);
        $store = $this->storeWithFinalizationFailure();
        $db = $store->connection();
        $db->failIntent = true;
        $service = $reset
            ? new PasswordReset(
                $store,
                $this->mailer,
                $this->hashers,
                $this->settings,
                new AccountTokenFinalization($store),
            )
            : new RegistrationService(
                $store,
                $this->hashers,
                $this->mailer,
                $this->settings,
                new AccountTokenFinalization($store),
            );
        $this->beforeMail = static fn() => self::fail('SMTP doit attendre le commit des deux écritures.');
        try {
            try {
                $reset ? $service->requestForEmail($email) : $service->resend($email);
                self::fail('L’écriture de l’intention doit échouer.');
            } catch (RetryableException) {
                $inspection = $this->orm->connection();
                self::assertSame(
                    [$old],
                    $inspection->fetchFirstColumn('SELECT id FROM jeton_compte WHERE utilisateur_id = ?', [$id]),
                );
                self::assertSame([], $this->messages);
            }
        } finally {
            $db->close();
        }
    }

    public static function receiptCases(): iterable
    {
        yield 'réinitialisation acceptée après trois échecs SQL' => [true, true, false];
        yield 'réinitialisation refusée après erreur SQL non réessayable' => [true, false, true];
        yield 'validation acceptée après trois échecs SQL' => [false, true, false];
    }

    #[DataProvider('receiptCases')]
    public function testKnownOutcomeIsRecoveredFromPrivateReceipt(bool $reset, bool $sent, bool $nonRetryable): void
    {
        [$email, $id] = $this->createUser($reset);
        $type = $reset ? 'reinitialisation' : 'validation_email';
        [$oldToken, $old] = $this->createToken($id, $type);
        [$newToken, $replacement] = $this->createToken($id, $type);
        $receiptDirectory = sys_get_temp_dir() . '/unishare-receipt-' . bin2hex(random_bytes(8));
        $store = $this->storeWithFinalizationFailure();
        $writer = $store->connection();
        $writer->confirmationFailures = 3;
        $writer->nonRetryableConfirmation = $nonRetryable;
        $writer->armed = true;
        $db = $this->orm->connection();
        $publisher = new AccountTokenFinalization($store, receiptDirectory: $receiptDirectory);
        $worker = new AccountTokenFinalization($this->orm, receiptDirectory: $receiptDirectory);
        $receipt = $receiptDirectory . '/' . $replacement . '.result';
        try {
            $publisher->enqueue(
                $writer,
                $replacement,
                $db->fetchOne('SELECT expire_le FROM jeton_compte WHERE id = ?', [$replacement]),
            );
            $publisher->recordAndFinalize($replacement, $sent);
            self::assertSame($nonRetryable ? 1 : 3, $writer->confirmationAttempts);
            self::assertNull($db->fetchOne('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ?', [$replacement]));
            self::assertSame((string) (int) $sent, file_get_contents($receipt));

            $db->beginTransaction();
            try {
                $db->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$id]);
                $token = $sent ? $oldToken : $newToken;
                self::assertFalse($worker->consume($db, $id, $type, hash('sha256', $token)));
            } finally {
                $db->rollBack();
            }

            if (!$reset) {
                $db->update('jeton_finalisation', ['cree_le' => '2000-01-01 00:00:00'], ['jeton_id' => $replacement]);
                $registration = new RegistrationService(
                    $this->orm,
                    $this->hashers,
                    $this->mailer,
                    $this->settings,
                    $worker,
                );
                $this->beforeMail = static fn() => self::fail('Le reçu confirme déjà cet envoi.');
                $registration->resend($email);
            }

            self::assertSame(['processed' => 1, 'deferred' => 0], $worker->run());
            self::assertFileDoesNotExist($receipt);
            self::assertFalse(
                $db->fetchOne('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ?', [$replacement]),
            );
            self::assertSame($sent, $db->fetchOne('SELECT utilise_le FROM jeton_compte WHERE id = ?', [$old]) !== null);
            self::assertSame(
                $sent,
                $db->fetchOne('SELECT id FROM jeton_compte WHERE id = ?', [$replacement]) !== false,
            );
            self::assertSame([], $this->messages);
        } finally {
            $writer->close();
            (new Filesystem())->remove($receiptDirectory);
        }
    }

    public function testContainerCommandRecoversThePrivateReceiptFromTheAccountService(): void
    {
        [$email, $id] = $this->createUser(true);
        [, $old] = $this->createToken($id, 'reinitialisation');
        $inspection = $this->orm->connection();
        $locker = DriverManager::getConnection($inspection->getParams());
        $receiptDirectory = $this->kernel->getProjectDir() . '/var/token-outcomes/test';
        $receipt = null;
        $replacement = null;
        $updatesBefore = null;
        $transport = $this->createMock(MailerInterface::class);
        $transport
            ->expects(self::once())
            ->method('send')
            ->willReturnCallback(function (Email $message) use (
                $locker,
                $inspection,
                $receiptDirectory,
                &$receipt,
                &$replacement,
                &$updatesBefore,
            ): void {
                $this->messages[] = $message;
                $token = $this->token('reset-mot-de-passe');
                $locker->beginTransaction();
                $replacement = $locker->fetchOne(
                    'SELECT f.jeton_id FROM jeton_finalisation f JOIN jeton_compte j ON j.id = f.jeton_id
                     WHERE j.jeton_hash = ? FOR UPDATE',
                    [hash('sha256', $token)],
                );
                self::assertIsInt($replacement);
                $receipt = $receiptDirectory . '/' . $replacement . '.result';
                $updatesBefore = (int) $inspection->fetchAssociative("SHOW SESSION STATUS LIKE 'Com_update'")['Value'];
            });
        $container = $this->kernel->getContainer()->get('test.service_container');
        $container->set(MailerInterface::class, $transport);
        $reset = $container->get(PasswordReset::class);

        try {
            self::assertStringEndsWith('_test', $locker->fetchOne('SELECT DATABASE()'));
            self::assertTrue($reset->requestForEmail($email));
            $updatesAfter = (int) $inspection->fetchAssociative("SHOW SESSION STATUS LIKE 'Com_update'")['Value'];
            self::assertSame(3, $updatesAfter - $updatesBefore);
            self::assertFileExists($receipt);
            self::assertSame('1', file_get_contents($receipt));
            self::assertNull(
                $inspection->fetchOne('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ?', [$replacement]),
            );

            $locker->rollBack();
            $application = new Application($this->kernel);
            $command = new CommandTester($application->find('app:finalize-account-tokens'));
            $command->execute([]);

            $command->assertCommandIsSuccessful();
            self::assertStringContainsString('traités=1 différés=0', $command->getDisplay());
            self::assertFileDoesNotExist($receipt);
            self::assertFalse(
                $inspection->fetchOne('SELECT jeton_id FROM jeton_finalisation WHERE jeton_id = ?', [$replacement]),
            );
            self::assertNotNull($inspection->fetchOne('SELECT utilise_le FROM jeton_compte WHERE id = ?', [$old]));
            self::assertTrue($reset->reset($this->token('reset-mot-de-passe'), 'new-password-after-retry'));
            self::assertCount(1, $this->messages);
        } finally {
            if ($locker->isTransactionActive()) {
                $locker->rollBack();
            }
            if ($receipt !== null) {
                (new Filesystem())->remove($receipt);
            }
            $locker->close();
        }
    }

    public function testWorkerPersistsThroughLocksAndProcessesTheOtherDueTask(): void
    {
        $email = $this->emails[] = bin2hex(random_bytes(8)) . '@example.invalid';
        $healthyEmail = $this->emails[] = bin2hex(random_bytes(8)) . '@example.invalid';
        $this->registration->register($email, 'Camille', 'Test', 'HAG-1', 'registration-password');
        $this->registration->register($healthyEmail, 'Alex', 'Test', 'HAG-2', 'registration-password');
        $user = $this->orm->one('utilisateur', ['email' => $email]);
        $healthyId = $this->orm->one('utilisateur', ['email' => $healthyEmail])['id'];
        $db = $this->orm->connection();
        $tokenId = (int) $db->fetchOne('SELECT id FROM jeton_compte WHERE utilisateur_id = ?', [$user['id']]);
        $healthyToken = (int) $db->fetchOne('SELECT id FROM jeton_compte WHERE utilisateur_id = ?', [$healthyId]);
        $locker = DriverManager::getConnection($db->getParams());
        self::assertStringEndsWith('_test', (string) $locker->fetchOne('SELECT DATABASE()'));
        $originalTimeout = (int) $db->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        $worker = new AccountTokenFinalization($this->orm);
        try {
            $worker->enqueue(
                $db,
                $tokenId,
                $db->fetchOne('SELECT expire_le FROM jeton_compte WHERE id = ?', [$tokenId]),
            );
            $locker->beginTransaction();
            $locker->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$user['id']]);
            $locker->fetchOne('SELECT id FROM jeton_compte WHERE id = ? FOR UPDATE', [$tokenId]);
            $worker->recordAndFinalize($tokenId, false);
            self::assertSame(
                ['envoye' => 0],
                $locker->fetchAssociative('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ?', [$tokenId]),
            );
            self::assertSame($originalTimeout, (int) $db->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout'));
            $db->update('jeton_finalisation', ['disponible_le' => '2000-01-01 00:00:00'], ['jeton_id' => $tokenId]);
            $db->insert('jeton_finalisation', [
                'jeton_id' => $healthyToken,
                'envoye' => 0,
                'disponible_le' => '2000-01-02 00:00:00',
            ]);

            $command = new CommandTester((new Application($this->kernel))->find('app:finalize-account-tokens'));
            self::assertSame(0, $command->execute([]));
            self::assertStringContainsString('traités=1 différés=1', $command->getDisplay());
            self::assertSame($originalTimeout, (int) $db->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout'));
            self::assertSame(
                1,
                (int) $db->fetchOne(
                    'SELECT COUNT(*) FROM jeton_finalisation WHERE jeton_id = ? AND disponible_le > UTC_TIMESTAMP()',
                    [$tokenId],
                ),
            );
            self::assertNotFalse($db->fetchOne('SELECT id FROM jeton_compte WHERE id = ?', [$tokenId]));
            self::assertFalse($db->fetchOne('SELECT id FROM jeton_compte WHERE id = ?', [$healthyToken]));
            self::assertFalse(
                $db->fetchOne('SELECT jeton_id FROM jeton_finalisation WHERE jeton_id = ?', [$healthyToken]),
            );
        } finally {
            $locker->close();
        }
        self::assertSame(['processed' => 0, 'deferred' => 0], $worker->run());

        $db->delete('jeton_compte', ['id' => $tokenId]);
        try {
            $db->update('jeton_finalisation', ['disponible_le' => '2000-01-01 00:00:00'], ['jeton_id' => $tokenId]);
            self::assertSame(['processed' => 1, 'deferred' => 0], $worker->run());
            self::assertFalse($db->fetchOne('SELECT jeton_id FROM jeton_finalisation WHERE jeton_id = ?', [$tokenId]));
        } finally {
            $db->delete('jeton_finalisation', ['jeton_id' => $tokenId]);
        }
    }

    public function testRetryDoesNotReplayInsideAnOuterTransaction(): void
    {
        $db = $this->orm->connection();
        $db->beginTransaction();
        $attempts = 0;
        $failure = new class extends \RuntimeException implements RetryableException {};
        try {
            $this->orm->transactionalWithRetry(static function () use (&$attempts, $failure): void {
                ++$attempts;
                throw $failure;
            });
            self::fail('L’exception doit remonter à la transaction englobante.');
        } catch (RetryableException $error) {
            self::assertSame($failure, $error);
            self::assertSame(1, $attempts);
            self::assertSame(1, $db->getTransactionNestingLevel());
        } finally {
            $db->rollBack();
        }
    }
}

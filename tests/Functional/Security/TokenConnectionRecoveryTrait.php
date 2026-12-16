<?php

namespace App\Tests\Functional\Security;

use App\Command\FinalizeAccountTokensCommand;
use App\Service\Security\AccountTokenFinalization;
use App\Service\Security\PasswordReset;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

trait TokenConnectionRecoveryTrait
{
    #[TestWith([null])]
    #[TestWith([1927])]
    #[TestWith([2013])]
    public function testWorkerStopsWhenItLosesTheSqlSessionHoldingItsLock(?int $errorCode): void
    {
        [, $id] = $this->createUser(true);
        [, $old] = $this->createToken($id, 'reinitialisation');
        [, $replacement] = $this->createToken($id, 'reinitialisation');
        [, $otherId] = $this->createUser(true);
        [, $otherToken] = $this->createToken($otherId, 'reinitialisation');
        $db = $this->orm->connection();
        $store = $this->storeWithFinalizationFailure();
        $writer = $store->connection();
        $directory = sys_get_temp_dir() . '/unishare-receipt-' . bin2hex(random_bytes(8));
        $receipt = $directory . '/' . $replacement . '.result';
        $filesystem = new Filesystem();
        $worker = new AccountTokenFinalization($store, receiptDirectory: $directory);

        try {
            $worker->enqueue($db, $replacement, $db->fetchOne('SELECT UTC_TIMESTAMP() + INTERVAL 30 MINUTE'));
            $worker->enqueue($db, $otherToken, $db->fetchOne('SELECT UTC_TIMESTAMP() - INTERVAL 1 MINUTE'));
            $db->update('jeton_finalisation', ['envoye' => 1], ['jeton_id' => $otherToken]);
            $filesystem->dumpFile($receipt, '1');
            $receiptTime = filemtime($receipt);
            $session = (int) $writer->fetchOne('SELECT CONNECTION_ID()');
            self::assertNotSame((int) $db->fetchOne('SELECT CONNECTION_ID()'), $session);
            $lock = hash('sha256', $db->getDatabase() . ':account-token-finalization');
            $writer->confirmationErrorCode = $errorCode;
            $writer->beforeConfirmation = static function () use ($db, $lock, $session, $errorCode): void {
                self::assertSame($session, (int) $db->fetchOne('SELECT IS_USED_LOCK(?)', [$lock]));
                if ($errorCode === null) {
                    $db->executeStatement('KILL CONNECTION ' . $session);
                }
            };

            $command = new CommandTester(new FinalizeAccountTokensCommand($worker));
            self::assertSame(1, $command->execute([]));
            self::assertStringContainsString('Échec SQL pendant la finalisation', $command->getDisplay());
            self::assertFalse($writer->isConnected());
            self::assertFalse($writer->isTransactionActive());
            self::assertSame(1, $writer->lockTimeoutWrites);
            self::assertSame(0, $writer->rollbackAttempts);
            // MariaDB peut encore terminer la session après KILL CONNECTION.
            self::assertSame(1, (int) $db->fetchOne('SELECT GET_LOCK(?, 5)', [$lock]));
            self::assertSame(1, (int) $db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]));
            clearstatcache(true, $receipt);
            self::assertSame($receiptTime, filemtime($receipt));
            self::assertSame('1', file_get_contents($receipt));
            self::assertNull($db->fetchOne('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ?', [$replacement]));
            self::assertSame(
                1,
                (int) $db->fetchOne('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ?', [$otherToken]),
            );

            $recovery = new AccountTokenFinalization($this->orm, receiptDirectory: $directory);
            self::assertSame(['processed' => 2, 'deferred' => 0], $recovery->run());
            self::assertFileDoesNotExist($receipt);
            self::assertNotNull($db->fetchOne('SELECT utilise_le FROM jeton_compte WHERE id = ?', [$old]));
            self::assertSame([], $this->messages);
        } finally {
            $writer->close();
            $filesystem->remove($directory);
        }
    }

    #[TestWith([1927, false])]
    #[TestWith([1927, true])]
    #[TestWith([2013, false])]
    #[TestWith([2013, true])]
    public function testWorkerResumesAfterAnUncertainCommitWithoutResending(int $code, bool $committed): void
    {
        [$email, $id] = $this->createUser(true);
        [, $old] = $this->createToken($id, 'reinitialisation');
        [, $otherId] = $this->createUser(true);
        [, $otherToken] = $this->createToken($otherId, 'reinitialisation');
        $db = $this->orm->connection();
        $publisherStore = $this->storeWithFinalizationFailure();
        $publisher = $publisherStore->connection();
        $publisher->confirmationFailures = 3;
        $publisher->armed = true;
        $fault = new CommitLossMiddleware($code, $committed);
        $store = $this->storeWithFinalizationFailure($fault);
        $writer = $store->connection();
        $directory = sys_get_temp_dir() . '/unishare-receipt-' . bin2hex(random_bytes(8));
        $filesystem = new Filesystem();

        try {
            $reset = new PasswordReset(
                $publisherStore,
                $this->mailer,
                $this->hashers,
                $this->settings,
                new AccountTokenFinalization($publisherStore, receiptDirectory: $directory),
            );
            self::assertTrue($reset->requestForEmail($email));
            self::assertSame(3, $publisher->confirmationAttempts);
            self::assertCount(1, $this->messages);
            $token = $this->token('reset-mot-de-passe');
            $replacement = $db->fetchOne('SELECT id FROM jeton_compte WHERE jeton_hash = ?', [hash('sha256', $token)]);
            self::assertIsInt($replacement);
            $receipt = $directory . '/' . $replacement . '.result';
            self::assertSame('1', file_get_contents($receipt));
            $receiptTime = filemtime($receipt);

            $worker = new AccountTokenFinalization($store, receiptDirectory: $directory);
            $worker->enqueue($db, $otherToken, $db->fetchOne('SELECT UTC_TIMESTAMP() - INTERVAL 1 MINUTE'));
            $db->update('jeton_finalisation', ['envoye' => 1], ['jeton_id' => $otherToken]);
            $lock = hash('sha256', $db->getDatabase() . ':account-token-finalization');
            $session = (int) $writer->fetchOne('SELECT CONNECTION_ID()');
            $fault->beforeCommit = static function () use ($db, $lock, $session): void {
                self::assertSame($session, (int) $db->fetchOne('SELECT IS_USED_LOCK(?)', [$lock]));
            };

            try {
                $worker->run();
                self::fail('La perte pendant COMMIT doit interrompre le lot.');
            } catch (ConnectionLost $error) {
                self::assertSame($code, $error->getCode());
                self::assertSame('Fixture commit connection loss', $error->getPrevious()?->getMessage());
            }
            self::assertFalse($writer->isConnected());
            self::assertFalse($writer->isTransactionActive());
            self::assertSame(0, $writer->rollbackAttempts);
            self::assertSame(1, $writer->lockTimeoutWrites);
            self::assertSame(1, (int) $db->fetchOne('SELECT GET_LOCK(?, 5)', [$lock]));
            self::assertSame(1, (int) $db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]));
            clearstatcache(true, $receipt);
            self::assertSame($receiptTime, filemtime($receipt));
            $sent = $db->fetchOne('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ?', [$replacement]);
            self::assertSame($committed ? 1 : null, $sent === null ? null : (int) $sent);
            self::assertSame(
                1,
                (int) $db->fetchOne('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ?', [$otherToken]),
            );
            self::assertNull($db->fetchOne('SELECT utilise_le FROM jeton_compte WHERE id = ?', [$old]));

            $recovery = new AccountTokenFinalization($this->orm, receiptDirectory: $directory);
            self::assertSame(['processed' => 2, 'deferred' => 0], $recovery->run());
            self::assertFileDoesNotExist($receipt);
            self::assertNotNull($db->fetchOne('SELECT utilise_le FROM jeton_compte WHERE id = ?', [$old]));
            self::assertTrue($this->reset->reset($token, 'password-after-uncertain-commit'));
            self::assertCount(1, $this->messages);
        } finally {
            $writer->close();
            $publisher->close();
            $filesystem->remove($directory);
        }
    }

    #[TestWith([1927, false])]
    #[TestWith([2013, true])]
    public function testInitialSendKeepsTheReceiptWhenItsCommitOutcomeIsUncertain(int $code, bool $committed): void
    {
        [$email, $id] = $this->createUser(true);
        [, $old] = $this->createToken($id, 'reinitialisation');
        $db = $this->orm->connection();
        $fault = new CommitLossMiddleware($code, $committed);
        $store = $this->storeWithFinalizationFailure($fault);
        $writer = $store->connection();
        $directory = sys_get_temp_dir() . '/unishare-receipt-' . bin2hex(random_bytes(8));

        try {
            $reset = new PasswordReset(
                $store,
                $this->mailer,
                $this->hashers,
                $this->settings,
                new AccountTokenFinalization($store, receiptDirectory: $directory),
            );
            $this->duringSend = static function () use ($fault, $writer): void {
                self::assertFalse($writer->isTransactionActive());
                $fault->beforeCommit = static fn() => null;
            };
            self::assertTrue($reset->requestForEmail($email));
            self::assertFalse($writer->isConnected());
            self::assertSame(0, $writer->rollbackAttempts);
            self::assertCount(1, $this->messages);
            $token = $this->token('reset-mot-de-passe');
            $replacement = $db->fetchOne('SELECT id FROM jeton_compte WHERE jeton_hash = ?', [hash('sha256', $token)]);
            self::assertIsInt($replacement);
            $receipt = $directory . '/' . $replacement . '.result';
            self::assertSame('1', file_get_contents($receipt));
            $sent = $db->fetchOne('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ?', [$replacement]);
            self::assertSame($committed ? 1 : null, $sent === null ? null : (int) $sent);

            $recovery = new AccountTokenFinalization($this->orm, receiptDirectory: $directory);
            self::assertSame(['processed' => 1, 'deferred' => 0], $recovery->run());
            self::assertFileDoesNotExist($receipt);
            self::assertNotNull($db->fetchOne('SELECT utilise_le FROM jeton_compte WHERE id = ?', [$old]));
            self::assertTrue($this->reset->reset($token, 'password-after-first-commit'));
            self::assertCount(1, $this->messages);
        } finally {
            $writer->close();
            (new Filesystem())->remove($directory);
        }
    }

    #[DataProvider('connectionLossCodes')]
    public function testResetPreservesDeliveryAndReceiptWhenReleasingTheLockLosesTheConnection(int $code): void
    {
        [$email, $id] = $this->createUser(true);
        [, $old] = $this->createToken($id, 'reinitialisation');
        $directory = sys_get_temp_dir() . '/unishare-receipt-' . bin2hex(random_bytes(8));
        $store = $this->storeWithFinalizationFailure();
        $writer = $store->connection();
        $writer->confirmationFailures = 1;
        $writer->nonRetryableConfirmation = true;
        $writer->releaseLockErrorCode = $code;
        $writer->armed = true;
        $db = $this->orm->connection();
        $reset = new PasswordReset(
            $store,
            $this->mailer,
            $this->hashers,
            $this->settings,
            new AccountTokenFinalization($store, receiptDirectory: $directory),
        );
        try {
            self::assertTrue($reset->requestForEmail($email));
            self::assertFalse($writer->isConnected());
            self::assertSame(1, $writer->confirmationAttempts);
            $lock = hash('sha256', $db->getDatabase() . ':reset:' . $id);
            self::assertSame(1, (int) $db->fetchOne('SELECT GET_LOCK(?, 5)', [$lock]));
            self::assertSame(1, (int) $db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]));
            $replacement = $db->fetchOne('SELECT id FROM jeton_compte WHERE utilisateur_id = ? AND jeton_hash = ?', [
                $id,
                hash('sha256', $this->token('reset-mot-de-passe')),
            ]);
            self::assertIsInt($replacement);
            $receipt = $directory . '/' . $replacement . '.result';
            self::assertFileExists($receipt);
            self::assertSame('1', file_get_contents($receipt));
            self::assertNull($db->fetchOne('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ?', [$replacement]));

            $worker = new AccountTokenFinalization($this->orm, receiptDirectory: $directory);
            self::assertSame(['processed' => 1, 'deferred' => 0], $worker->run());
            self::assertFileDoesNotExist($receipt);
            self::assertNotNull($db->fetchOne('SELECT utilise_le FROM jeton_compte WHERE id = ?', [$old]));
            self::assertTrue($reset->reset($this->token('reset-mot-de-passe'), 'new-password-after-retry'));
            self::assertCount(1, $this->messages);
        } finally {
            $writer->close();
            (new Filesystem())->remove($directory);
        }
    }

    #[DataProvider('connectionLossCodes')]
    public function testResetDoesNotRestoreTheTimeoutOnALostSession(int $code): void
    {
        [$email, $id] = $this->createUser(true);
        [, $tokenId] = $this->createToken($id, 'reinitialisation');
        $db = $this->orm->connection();
        $expiry = $db->fetchOne('SELECT UTC_TIMESTAMP() + INTERVAL 1 HOUR');
        $db->update('jeton_compte', ['expire_le' => $expiry], ['id' => $tokenId]);
        (new AccountTokenFinalization($this->orm))->enqueue($db, $tokenId, $expiry);

        $store = $this->storeWithFinalizationFailure();
        $writer = $store->connection();
        $writer->lockedReadErrorCode = $code;
        $reset = new PasswordReset(
            $store,
            $this->mailer,
            $this->hashers,
            $this->settings,
            new AccountTokenFinalization($store),
        );
        try {
            try {
                $reset->requestForEmail($email);
                self::fail('La coupure doit interrompre la demande.');
            } catch (ConnectionLost $error) {
                self::assertSame($code, $error->getCode());
                self::assertSame('Fixture locked read error', $error->getPrevious()?->getMessage());
            }
            self::assertSame(1, $writer->lockTimeoutWrites);
            self::assertFalse($writer->isConnected());
            self::assertFalse($writer->isTransactionActive());
            self::assertSame([], $this->messages);
            self::assertCount(1, $this->orm->rows('jeton_compte', ['utilisateur_id' => $id]));
            $lock = hash('sha256', $db->getDatabase() . ':reset:' . $id);
            self::assertSame(1, (int) $db->fetchOne('SELECT GET_LOCK(?, 5)', [$lock]));
            self::assertSame(1, (int) $db->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]));

            $writer->lockedReadErrorCode = null;
            $db->update('jeton_finalisation', ['envoye' => 0], ['jeton_id' => $tokenId]);
            self::assertTrue($reset->requestForUser($id));
            self::assertCount(1, $this->messages);
        } finally {
            $writer->close();
        }
    }

    #[DataProvider('connectionLossCodes')]
    public function testExclusivePreservesTheOperationExceptionAfterConnectionLoss(int $code): void
    {
        $store = $this->storeWithFinalizationFailure();
        $db = $store->connection();
        $db->releaseLockErrorCode = $code;
        $originalError = new \RuntimeException('Fixture operation error');
        try {
            $store->exclusive('test-release-disconnect', static fn() => throw $originalError);
            self::fail('L’erreur de l’opération doit remonter.');
        } catch (\RuntimeException $error) {
            self::assertSame($originalError, $error);
            self::assertFalse($db->isConnected());
        } finally {
            $db->close();
        }
    }

    public function testExclusiveDoesNotReconnectAfterTheOperationClosedTheSession(): void
    {
        $store = $this->storeWithFinalizationFailure();
        $db = $store->connection();
        $db->releaseLockErrorCode = 1064;
        $originalError = new \RuntimeException('Fixture operation error');
        try {
            $store->exclusive('test-release-closed', static function () use ($db, $originalError): never {
                $db->close();
                throw $originalError;
            });
            self::fail('L’erreur de l’opération doit remonter.');
        } catch (\RuntimeException $error) {
            self::assertSame($originalError, $error);
            self::assertFalse($db->isConnected());
        } finally {
            $db->close();
        }
    }

    public function testExclusivePropagatesUnrelatedReleaseError(): void
    {
        $store = $this->storeWithFinalizationFailure();
        $db = $store->connection();
        $db->releaseLockErrorCode = 1064;
        try {
            $store->exclusive('test-release-error', static fn(): bool => true);
            self::fail('L’erreur de libération doit remonter.');
        } catch (DriverException $error) {
            self::assertSame(1064, $error->getCode());
            self::assertTrue($db->isConnected());
        } finally {
            $db->close();
        }
    }
}

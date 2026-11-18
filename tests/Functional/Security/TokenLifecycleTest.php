<?php

namespace App\Tests\Functional\Security;

use App\Command\FinalizeAccountTokensCommand;
use App\Kernel;
use App\Security\User;
use App\Service\Admin\AdminSettings;
use App\Service\Notification\ConfigurableMailerTransport;
use App\Service\Notification\UniShareMailer;
use App\Service\Persistence\OrmStore;
use App\Service\Security\AccountTokenFinalization;
use App\Service\Security\PasswordReset;
use App\Service\Security\RegistrationService;
use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Repository\RepositoryFactory;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;

final class TokenLifecycleTest extends TestCase
{
    private Kernel $kernel;
    private OrmStore $orm;
    private RegistrationService $registration;
    private PasswordReset $reset;
    private array $messages = [];
    private bool $fail = false;
    private array $emails = [];
    private $duringSend = null;
    private ?\Closure $beforeMail = null;
    private UniShareMailer $mailer;
    private PasswordHasherFactory $hashers;
    private AdminSettings $settings;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        $this->orm = new OrmStore($container->get('doctrine'));
        self::assertStringEndsWith('_test', $this->orm->connection()->fetchOne('SELECT DATABASE()'));
        $settings = new AdminSettings($this->orm, 'null://null', 'sender@example.invalid', 'fixture-secret');
        $transport = $this->createMock(MailerInterface::class);
        $transport->method('send')->willReturnCallback(function (Email $message): void {
            $this->beforeMail?->__invoke();
            if ($this->fail) {
                throw new UnexpectedResponseException('Fixture rejected by SMTP', 550);
            }
            $this->messages[] = $message;
            $callback = $this->duringSend;
            $this->duringSend = null;
            if ($callback !== null) {
                $callback($message);
            }
        });
        $mailer = new UniShareMailer(
            $transport,
            new NullLogger(),
            $container->get('router'),
            new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates')),
            'sender@example.invalid',
            'null://null',
            'https://example.invalid',
            'test',
            $settings,
        );
        $this->mailer = $mailer;
        $this->settings = $settings;
        $hashers = new PasswordHasherFactory([User::class => ['algorithm' => 'bcrypt', 'cost' => 4]]);
        $this->hashers = $hashers;
        $this->registration = new RegistrationService(
            $this->orm,
            $hashers,
            $mailer,
            $settings,
            new AccountTokenFinalization($this->orm),
        );
        $this->reset = new PasswordReset(
            $this->orm,
            $mailer,
            $hashers,
            $settings,
            new AccountTokenFinalization($this->orm),
        );
    }

    protected function tearDown(): void
    {
        if ($this->orm->connection()->isTransactionActive()) {
            $this->orm->connection()->rollBack();
        }
        foreach ($this->emails as $email) {
            $this->orm->connection()->executeStatement(
                'DELETE f FROM jeton_finalisation f JOIN jeton_compte j ON j.id = f.jeton_id
                 JOIN utilisateur u ON u.id = j.utilisateur_id WHERE u.email = ?',
                [$email],
            );
            $this->orm->connection()->delete('utilisateur', ['email' => $email]);
        }
        $this->kernel->shutdown();
    }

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

    public static function tokenTypes(): iterable
    {
        yield 'validation' => [false];
        yield 'réinitialisation' => [true];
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

    public static function connectionLossCodes(): iterable
    {
        yield 'serveur parti' => [2006];
        yield 'session interrompue par MariaDB' => [1927];
        yield 'connexion perdue pendant la requête' => [2013];
        yield 'session déconnectée' => [4031];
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

    private function storeWithFinalizationFailure(?Middleware $middleware = null): OrmStore
    {
        $params = $this->orm->connection()->getParams();
        $params['wrapperClass'] = FinalizationFailureConnection::class;
        $dbalConfiguration = clone $this->orm->connection()->getConfiguration();
        if ($middleware !== null) {
            $dbalConfiguration->setMiddlewares([...$dbalConfiguration->getMiddlewares(), $middleware]);
        }
        $db = DriverManager::getConnection($params, $dbalConfiguration);
        self::assertStringEndsWith('_test', (string) $db->fetchOne('SELECT DATABASE()'));
        $configuration = clone $this->orm->manager()->getConfiguration();
        $configuration->setRepositoryFactory(
            new class implements RepositoryFactory {
                public function getRepository(EntityManagerInterface $manager, string $name): EntityRepository
                {
                    return new EntityRepository($manager, $manager->getClassMetadata($name));
                }
            },
        );
        $manager = new EntityManager($db, $configuration);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);

        return new OrmStore($registry);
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

    private function createUser(bool $reset): array
    {
        $email = $this->emails[] = bin2hex(random_bytes(8)) . '@example.invalid';
        $id = $this->orm
            ->insert('utilisateur', [
                'email' => $email,
                'prenom' => 'Camille',
                'nom' => 'Test',
                'role' => 'ROLE_ENSEIGNANT',
                'mot_de_passe_hash' => 'fixture',
                'cree_le' => '2020-01-01 00:00:00',
                'email_verifie_le' => $reset ? '2020-01-01 00:00:00' : null,
                'approuve_le' => $reset ? '2020-01-01 00:00:00' : null,
            ])
            ->getId();

        return [$email, $id];
    }

    private function createToken(int $id, string $type): array
    {
        $token = bin2hex(random_bytes(32));
        $entity = $this->orm->insert('jeton_compte', [
            'utilisateur_id' => $id,
            'type' => $type,
            'jeton_hash' => hash('sha256', $token),
            'expire_le' => $this->orm->connection()->fetchOne('SELECT UTC_TIMESTAMP() + INTERVAL 30 MINUTE'),
        ]);

        return [$token, $entity->getId()];
    }

    private function consume(bool $reset, string $token): bool
    {
        return $reset
            ? $this->reset->reset($token, 'new-password-after-reset')
            : $this->registration->verify($token, 'new-registration-password');
    }

    private function assertCanConsumeWithoutChangingTokens(bool $canConsume, bool $reset, string $token): void
    {
        $db = $this->orm->connection();
        $db->beginTransaction();
        try {
            self::assertSame($canConsume, $this->consume($reset, $token));
        } finally {
            $db->rollBack();
            $this->orm->manager()->clear();
        }
    }

    private function token(string $path): string
    {
        self::assertSame(
            1,
            preg_match('~/' . $path . '/([a-f0-9]{64})~', end($this->messages)->getTextBody(), $matches),
        );
        return $matches[1];
    }
}

final class FinalizationFailureConnection extends Connection
{
    public bool $armed = false;
    public int $finalizationAttempts = 0;
    public int $failures = 1;
    public int $failuresAfterWrite = 0;
    public int $confirmationAttempts = 0;
    public int $confirmationFailures = 0;
    public bool $nonRetryableConfirmation = false;
    public ?int $releaseLockErrorCode = null;
    public ?int $lockedReadErrorCode = null;
    public int $lockTimeoutWrites = 0;
    public bool $failIntent = false;
    public ?\Closure $beforeSmtpSettings = null;
    public ?\Closure $afterResetSnapshot = null;
    public ?\Closure $beforeConfirmation = null;
    public ?int $confirmationErrorCode = null;
    public int $rollbackAttempts = 0;

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        $rows = parent::fetchAllAssociative($query, $params, $types);
        if (str_contains($query, 'INTERVAL 59 MINUTE')) {
            $this->afterResetSnapshot?->__invoke($rows);
        }

        return $rows;
    }

    public function executeQuery(
        string $sql,
        array $params = [],
        array $types = [],
        ?QueryCacheProfile $qcp = null,
    ): Result {
        if (
            $this->lockedReadErrorCode !== null &&
            $sql === 'SELECT envoye FROM jeton_finalisation WHERE jeton_id = ? FOR UPDATE'
        ) {
            $error = new class ('Fixture locked read error', 'HY000', $this->lockedReadErrorCode) extends
                AbstractException {};
            throw $this->convertExceptionDuringQuery($error, $sql, $params, $types);
        }
        if (
            $this->beforeSmtpSettings !== null &&
            str_starts_with($sql, 'SELECT cle, valeur FROM parametre') &&
            in_array('mail_host', $params, true)
        ) {
            ($this->beforeSmtpSettings)();
            throw new class extends \RuntimeException implements Exception {};
        }

        return parent::executeQuery($sql, $params, $types, $qcp);
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if ($this->releaseLockErrorCode !== null && $query === 'SELECT RELEASE_LOCK(?)') {
            $error = new class ('Fixture release error', 'HY000', $this->releaseLockErrorCode) extends
                AbstractException {};
            throw $this->convertExceptionDuringQuery($error, $query, $params, $types);
        }
        if ($this->armed && $query === 'SELECT id FROM utilisateur WHERE id = ? FOR UPDATE') {
            ++$this->finalizationAttempts;
            if ($this->finalizationAttempts <= $this->failures && $this->finalizationAttempts !== 3) {
                throw new class extends \RuntimeException implements RetryableException {};
            }
        }

        return parent::fetchOne($query, $params, $types);
    }

    public function rollBack(): void
    {
        ++$this->rollbackAttempts;
        parent::rollBack();
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        if (str_starts_with($sql, 'SET SESSION innodb_lock_wait_timeout = ')) {
            ++$this->lockTimeoutWrites;
        }
        if ($this->failIntent && str_starts_with($sql, 'INSERT INTO jeton_finalisation')) {
            throw new class extends \RuntimeException implements RetryableException {};
        }
        if (str_starts_with($sql, 'UPDATE jeton_finalisation SET envoye')) {
            $this->beforeConfirmation?->__invoke();
            if ($this->confirmationErrorCode !== null) {
                $error = new class ('Fixture confirmation error', 'HY000', $this->confirmationErrorCode) extends
                    AbstractException {};
                throw $this->convertExceptionDuringQuery($error, $sql, $params, $types);
            }
            if ($this->armed && ++$this->confirmationAttempts <= $this->confirmationFailures) {
                if ($this->nonRetryableConfirmation) {
                    throw new class extends \RuntimeException implements \Doctrine\DBAL\Exception {};
                }
                throw new class extends \RuntimeException implements RetryableException {};
            }
        }
        $affected = parent::executeStatement($sql, $params, $types);
        if (
            $this->armed &&
            $this->finalizationAttempts === 3 &&
            str_starts_with($sql, 'DELETE FROM jeton_finalisation')
        ) {
            ++$this->failuresAfterWrite;
            throw new class extends \RuntimeException implements RetryableException {};
        }

        return $affected;
    }
}

final class CommitLossMiddleware implements Middleware
{
    public ?\Closure $beforeCommit = null;

    public function __construct(public readonly int $code, public readonly bool $committed) {}

    public function wrap(Driver $driver): Driver
    {
        return new class ($driver, $this) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly CommitLossMiddleware $fault)
            {
                parent::__construct($driver);
            }

            public function connect(#[\SensitiveParameter] array $params): DriverConnection
            {
                return new class (parent::connect($params), $this->fault) extends AbstractConnectionMiddleware {
                    public function __construct(
                        DriverConnection $connection,
                        private readonly CommitLossMiddleware $fault,
                    ) {
                        parent::__construct($connection);
                    }

                    public function commit(): void
                    {
                        if ($this->fault->beforeCommit === null) {
                            parent::commit();
                            return;
                        }

                        ($this->fault->beforeCommit)();
                        $this->fault->beforeCommit = null;
                        if ($this->fault->committed) {
                            parent::commit();
                        }
                        throw new class ('Fixture commit connection loss', 'HY000', $this->fault->code) extends
                            AbstractException {};
                    }
                };
            }
        };
    }
}

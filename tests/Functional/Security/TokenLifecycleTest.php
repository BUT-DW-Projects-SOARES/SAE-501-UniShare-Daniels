<?php

namespace App\Tests\Functional\Security;

use App\Kernel;
use App\Security\User;
use App\Service\Admin\AdminSettings;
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
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Repository\RepositoryFactory;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

require_once __DIR__ . '/TokenFinalizationTrait.php';
require_once __DIR__ . '/TokenConnectionRecoveryTrait.php';
require_once __DIR__ . '/TokenDeliveryTrait.php';
require_once __DIR__ . '/TokenConsumptionAndReplacementTrait.php';

final class TokenLifecycleTest extends TestCase
{
    use TokenFinalizationTrait;
    use TokenConnectionRecoveryTrait;
    use TokenDeliveryTrait;
    use TokenConsumptionAndReplacementTrait;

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

    public static function tokenTypes(): iterable
    {
        yield 'validation' => [false];
        yield 'réinitialisation' => [true];
    }

    public static function connectionLossCodes(): iterable
    {
        yield 'serveur parti' => [2006];
        yield 'session interrompue par MariaDB' => [1927];
        yield 'connexion perdue pendant la requête' => [2013];
        yield 'session déconnectée' => [4031];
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

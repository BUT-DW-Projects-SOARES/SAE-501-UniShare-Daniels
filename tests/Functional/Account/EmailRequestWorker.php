<?php

namespace App\Tests\Functional\Account;

use App\Kernel;
use App\Security\User;
use App\Service\Admin\AdminSettings;
use App\Service\Notification\UniShareMailer;
use App\Service\Persistence\OrmStore;
use App\Service\Security\AccountProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\Persistence\AbstractManagerRegistry;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;

require dirname(__DIR__, 2) . '/bootstrap.php';

final class EmailRequestConnection extends Connection
{
    public string $directory;
    public string $worker;
    public bool $delivered = false;

    public function signal(string $stage, string $value = '1'): void
    {
        if (file_put_contents($this->directory . '/' . $this->worker . '.' . $stage, $value) === false) {
            throw new \RuntimeException('Cannot signal worker stage: ' . $stage);
        }
    }

    public function waitFor(string $stage): void
    {
        $deadline = microtime(true) + 10;
        while (!is_file($this->directory . '/' . $stage)) {
            if (microtime(true) >= $deadline) {
                throw new \RuntimeException('Timed out waiting for: ' . $stage);
            }
            usleep(10000);
        }
    }

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        $final = $this->delivered && str_starts_with($query, 'SELECT email, mot_de_passe_hash FROM utilisateur');
        if ($final) {
            if (!$this->isTransactionActive()) {
                throw new \RuntimeException('Final email validation must hold a transaction.');
            }
            $this->signal('enter');
        }
        $row = parent::fetchAssociative($query, $params, $types);
        if ($this->delivered && str_starts_with($query, 'SELECT * FROM changement_email')) {
            $this->signal('read');
            if ($this->worker === 'first') {
                $this->waitFor('release-first');
            }
        }
        return $row;
    }
}

$kernel = new Kernel('test', false);
try {
    $kernel->boot();
    $services = $kernel->getContainer()->get('test.service_container');
    $original = $services->get('doctrine')->getManager();
    $params = $original->getConnection()->getParams();
    $params['wrapperClass'] = EmailRequestConnection::class;
    $db = DriverManager::getConnection($params, $original->getConnection()->getConfiguration());
    if (!str_ends_with((string) $db->fetchOne('SELECT DATABASE()'), '_test')) {
        throw new \RuntimeException('Worker requires a test database.');
    }
    $db->executeStatement('SET SESSION innodb_lock_wait_timeout = 5');
    $db->directory = $argv[1];
    $db->worker = $argv[2];
    $db->signal('connection', (string) $db->fetchOne('SELECT CONNECTION_ID()'));
    $configuration = clone $original->getConfiguration();
    // Les repositories du conteneur utiliseraient la connexion du kernel, pas celle du worker.
    $configuration->setRepositoryFactory(
        new class implements \Doctrine\ORM\Repository\RepositoryFactory {
            public function getRepository(
                \Doctrine\ORM\EntityManagerInterface $manager,
                string $name,
            ): \Doctrine\ORM\EntityRepository {
                return new \Doctrine\ORM\EntityRepository($manager, $manager->getClassMetadata($name));
            }
        },
    );
    $manager = new EntityManager($db, $configuration);
    $registry = new class ($manager) extends AbstractManagerRegistry {
        public function __construct(private readonly EntityManager $manager)
        {
            parent::__construct('worker', ['default' => 'connection'], ['default' => 'manager'], 'default', 'default');
        }
        protected function getService(string $name): object
        {
            return $name === 'connection' ? $this->manager->getConnection() : $this->manager;
        }
        protected function resetService(string $name): void
        {
            throw new \RuntimeException('Worker manager unexpectedly closed.');
        }
    };
    $transport = new class ($db) implements MailerInterface {
        public function __construct(private readonly EmailRequestConnection $db) {}
        public function send(RawMessage $message, ?Envelope $envelope = null): void
        {
            if ($this->db->isTransactionActive()) {
                throw new \RuntimeException('SMTP must run outside the transaction.');
            }
            if (!preg_match('~/compte/confirmer-email/([a-f0-9]{64})~', $message->getTextBody(), $match)) {
                throw new \RuntimeException('Missing confirmation token.');
            }
            $this->db->signal('smtp', $match[1]);
            $this->db->waitFor('release-' . $this->db->worker . '-smtp');
            $this->db->delivered = true;
        }
    };
    $mailer = new UniShareMailer(
        $transport,
        new NullLogger(),
        $services->get('router'),
        $services->get('twig'),
        'sender@example.invalid',
        'null://null',
        'https://example.invalid',
        'test',
    );
    $profile = new AccountProfile(
        new OrmStore($registry),
        new PasswordHasherFactory([
            User::class => ['algorithm' => 'bcrypt', 'cost' => 4],
        ]),
        $mailer,
        $services->get(AdminSettings::class),
    );
    try {
        $profile->requestEmail((int) $argv[3], 'profil-secret-12345', $argv[4]);
        $db->signal('result', 'success');
    } catch (\DomainException $error) {
        $db->signal('result', $error->getMessage());
    }
} catch (\Throwable $error) {
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
} finally {
    if (isset($db)) {
        $db->close();
    }
    $kernel->shutdown();
}

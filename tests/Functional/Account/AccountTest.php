<?php

namespace App\Tests\Functional\Account;

use App\Security\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

require_once __DIR__ . '/AccountAdeTrait.php';
require_once __DIR__ . '/AccountProfileTrait.php';
require_once __DIR__ . '/AccountFormContentionTrait.php';
require_once __DIR__ . '/AccountSuspensionTrait.php';
require_once __DIR__ . '/AccountPasswordTrait.php';
require_once __DIR__ . '/AccountEmailChangeTrait.php';
require_once __DIR__ . '/AccountConcurrentEmailRequestsTrait.php';

final class AccountTest extends WebTestCase
{
    use AccountAdeTrait;
    use AccountProfileTrait;
    use AccountFormContentionTrait;
    use AccountSuspensionTrait;
    use AccountPasswordTrait;
    use AccountEmailChangeTrait;
    use AccountConcurrentEmailRequestsTrait;

    private Connection $database;
    private array $ids = [];
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            foreach ($this->ids as $id) {
                $this->database->delete('utilisateur', ['id' => $id]);
            }
        }
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }

    private function withLockedAccount(int $id, callable $check): void
    {
        $this->withCompetingTransaction(
            static fn(Connection $locker) => $locker->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [
                $id,
            ]),
            $check,
        );
    }

    private function withCompetingTransaction(callable $lock, callable $check): void
    {
        $locker = DriverManager::getConnection($this->database->getParams());
        self::assertStringEndsWith('_test', (string) $locker->fetchOne('SELECT DATABASE()'));
        $originalTimeout = (int) $this->database->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        $this->database->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            $locker->beginTransaction();
            $lock($locker);
            $check();
        } finally {
            $locker->close();
            $this->database->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . $originalTimeout);
        }
    }

    private function pendingEmailUrl(int $id, string $address): string
    {
        $token = bin2hex(random_bytes(32));
        $this->database->insert('changement_email', [
            'utilisateur_id' => $id,
            'nouvelle_adresse' => $address,
            'jeton_hash' => hash('sha256', $token),
            'expire_le' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);

        return '/compte/confirmer-email/' . $token;
    }

    private function emailProfile(callable $send): \App\Service\Security\AccountProfile
    {
        $services = self::getContainer();
        $transport = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $transport->method('send')->willReturnCallback(function (Email $mail) use ($send): void {
            self::assertFalse($this->database->isTransactionActive(), 'SMTP must run outside a SQL transaction.');
            $send($mail);
        });
        $mailer = new \App\Service\Notification\UniShareMailer(
            $transport,
            new \Psr\Log\NullLogger(),
            $services->get('router'),
            $services->get('twig'),
            'sender@example.invalid',
            'null://null',
            'https://example.invalid',
            'test',
        );
        return new \App\Service\Security\AccountProfile(
            new \App\Service\Persistence\OrmStore($services->get('doctrine')),
            new \Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory([
                User::class => ['algorithm' => 'bcrypt', 'cost' => 4],
            ]),
            $mailer,
            $services->get(\App\Service\Admin\AdminSettings::class),
        );
    }

    private function account(): User
    {
        $this->database = self::getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $this->database->fetchOne('SELECT DATABASE()'));
        $email = bin2hex(random_bytes(8)) . '@example.invalid';
        $hash = password_hash('profil-secret-12345', PASSWORD_DEFAULT);
        $now = gmdate('Y-m-d H:i:s');
        $this->database->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Camille',
            'nom' => 'Test',
            'ade_identifiant' => 'HAG-123',
            'mot_de_passe_hash' => $hash,
            'role' => 'ROLE_ENSEIGNANT',
            'email_verifie_le' => $now,
            'approuve_le' => $now,
            'cree_le' => $now,
        ]);
        $id = (int) $this->database->lastInsertId();
        $this->ids[] = $id;

        return new User($id, $email, 'Camille Test', 'ROLE_ENSEIGNANT', $hash);
    }
}

<?php

namespace App\Tests\Functional\Command;

use App\Command\SeedUsersCommand;
use App\Kernel;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SeedUsersCommandTest extends TestCase
{
    private Kernel $kernel;
    private Connection $database;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $this->database = $this->kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $this->database->fetchOne('SELECT DATABASE()'));
        $definition = $this->database->fetchAssociative('SHOW CREATE TABLE utilisateur')['Create Table'];
        $this->database->executeStatement(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $definition));
        $this->database->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            if ($this->database->isTransactionActive()) {
                $this->database->rollBack();
            }
            $this->database->executeStatement('DROP TEMPORARY TABLE IF EXISTS utilisateur');
        }
        $this->kernel->shutdown();
    }

    public function testProductionCreatesDistinctPasswordsAndPreservesExistingAccounts(): void
    {
        $teacherPassword = 'fixture-production-teacher-password';
        $adminPassword = 'fixture-production-administrator-password';
        $command = new CommandTester(new SeedUsersCommand($this->database, 'prod', $teacherPassword, $adminPassword));

        self::assertSame(Command::SUCCESS, $command->execute([]));
        $rows = $this->database->fetchAllAssociative(
            'SELECT email, role, mot_de_passe_hash, email_verifie_le, approuve_le FROM utilisateur ORDER BY email',
        );
        self::assertCount(3, $rows);
        foreach ($rows as $row) {
            $expectedPassword = $row['role'] === 'ROLE_ADMIN' ? $adminPassword : $teacherPassword;
            self::assertTrue(password_verify($expectedPassword, $row['mot_de_passe_hash']));
            self::assertFalse(password_verify('demo1234', $row['mot_de_passe_hash']));
            self::assertNotNull($row['email_verifie_le']);
            self::assertNotNull($row['approuve_le']);
        }

        $existingHashes = $this->database->fetchAllKeyValue('SELECT email, mot_de_passe_hash FROM utilisateur');
        self::assertSame(Command::SUCCESS, $command->execute([]));
        self::assertSame(
            $existingHashes,
            $this->database->fetchAllKeyValue('SELECT email, mot_de_passe_hash FROM utilisateur'),
        );

        $personalPassword = password_hash('fixture-user-chosen-password', PASSWORD_DEFAULT);
        $this->database->update(
            'utilisateur',
            ['mot_de_passe_hash' => $personalPassword],
            ['email' => 'admin@sae501.fr'],
        );
        self::assertSame(Command::SUCCESS, $command->execute([]));
        self::assertSame(
            $personalPassword,
            $this->database->fetchOne('SELECT mot_de_passe_hash FROM utilisateur WHERE email = ?', ['admin@sae501.fr']),
        );
    }

    public function testProductionUpgradesTheLegacyDemonstrationPassword(): void
    {
        $local = new CommandTester(new SeedUsersCommand($this->database, 'dev', '', ''));
        self::assertSame(Command::SUCCESS, $local->execute([]));
        $teacherPassword = 'fixture-production-teacher-password';
        $adminPassword = 'fixture-production-administrator-password';
        $production = new CommandTester(
            new SeedUsersCommand($this->database, 'prod', $teacherPassword, $adminPassword),
        );
        self::assertSame(Command::SUCCESS, $production->execute([]));

        foreach ($this->database->fetchAllAssociative('SELECT role, mot_de_passe_hash FROM utilisateur') as $row) {
            self::assertTrue(
                password_verify(
                    $row['role'] === 'ROLE_ADMIN' ? $adminPassword : $teacherPassword,
                    $row['mot_de_passe_hash'],
                ),
            );
            self::assertFalse(password_verify('demo1234', $row['mot_de_passe_hash']));
        }
    }

    public function testPresentationPasswordsMatchLocallyAndOnPlesk(): void
    {
        $production = new CommandTester(
            new SeedUsersCommand(
                $this->database,
                'prod',
                'fixture-production-teacher-password',
                'fixture-production-admin-password',
            ),
        );
        self::assertSame(Command::SUCCESS, $production->execute([]));

        $presentation = new CommandTester(new SeedUsersCommand($this->database, 'prod', '', '', true));
        self::assertSame(Command::SUCCESS, $presentation->execute([]));
        $hashes = $this->database->fetchAllKeyValue('SELECT email, mot_de_passe_hash FROM utilisateur');
        self::assertCount(3, $hashes);
        foreach ($hashes as $hash) {
            self::assertTrue(password_verify('demo1234', $hash));
        }
        self::assertSame(Command::SUCCESS, $presentation->execute([]));
        self::assertSame(
            $hashes,
            $this->database->fetchAllKeyValue('SELECT email, mot_de_passe_hash FROM utilisateur'),
        );

        $this->database->update(
            'utilisateur',
            ['mot_de_passe_hash' => password_hash('fixture-local-replacement', PASSWORD_DEFAULT)],
            ['email' => 'admin@sae501.fr'],
        );
        $local = new CommandTester(new SeedUsersCommand($this->database, 'dev', '', ''));
        self::assertSame(Command::SUCCESS, $local->execute([]));
        self::assertTrue(
            password_verify(
                'demo1234',
                $this->database->fetchOne('SELECT mot_de_passe_hash FROM utilisateur WHERE email = ?', [
                    'admin@sae501.fr',
                ]),
            ),
        );
    }

    public function testProductionRefusesSharedOrMissingPasswordsBeforeInsertion(): void
    {
        foreach (
            [['', ''], ['fixture-shared-production-password', 'fixture-shared-production-password']]
            as [$teacher, $admin]
        ) {
            $command = new CommandTester(new SeedUsersCommand($this->database, 'prod', $teacher, $admin));
            self::assertSame(Command::FAILURE, $command->execute([]));
            self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM utilisateur'));
        }
    }
}

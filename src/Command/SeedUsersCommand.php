<?php

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Initialise les comptes de démonstration selon la configuration de l’installation. */
#[AsCommand(name: 'app:seed-users', description: 'Créer les comptes de démonstration')]
final class SeedUsersCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $environment,
        private readonly string $productionPassword,
        private readonly string $productionAdminPassword,
        private readonly bool $useLocalPassword = false,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $database = (string) $this->connection->fetchOne('SELECT DATABASE()');
        $production = $this->environment === 'prod' || $database === 'soares_sae501_covoia';
        $useProductionPasswords = $production && !$this->useLocalPassword;
        if (
            $useProductionPasswords &&
            (strlen($this->productionPassword) < 20 ||
                strlen($this->productionPassword) > 72 ||
                strlen($this->productionAdminPassword) < 20 ||
                strlen($this->productionAdminPassword) > 72 ||
                $this->productionPassword === $this->productionAdminPassword)
        ) {
            $output->writeln('<error>Configurez deux mots de passe de production distincts (20 à 72 octets).</error>');

            return Command::FAILURE;
        }

        $accounts = [
            ['florian.seitz@sae501.fr', 'Florian', 'SEITZ', 'ROLE_ENSEIGNANT'],
            ['daniels.soares@sae501.fr', 'Daniels', 'SOARES', 'ROLE_ENSEIGNANT'],
            ['admin@sae501.fr', 'Admin', 'Groupe 1', 'ROLE_ADMIN'],
        ];

        $this->connection->transactional(function (Connection $connection) use (
            $accounts,
            $useProductionPasswords,
        ): void {
            foreach ($accounts as [$email, $firstName, $lastName, $role]) {
                $password = !$useProductionPasswords
                    ? 'demo1234'
                    : ($role === 'ROLE_ADMIN'
                        ? $this->productionAdminPassword
                        : $this->productionPassword);
                $existing = $connection->fetchOne(
                    'SELECT mot_de_passe_hash FROM utilisateur WHERE email = ? FOR UPDATE',
                    [$email],
                );
                if ($existing !== false) {
                    if (
                        (!$useProductionPasswords && !password_verify($password, $existing)) ||
                        ($useProductionPasswords &&
                            (password_verify('demo1234', $existing) ||
                                ($role === 'ROLE_ADMIN' && password_verify($this->productionPassword, $existing))))
                    ) {
                        $connection->update(
                            'utilisateur',
                            ['mot_de_passe_hash' => password_hash($password, PASSWORD_DEFAULT)],
                            ['email' => $email],
                        );
                    }
                    continue;
                }
                $connection->executeStatement(
                    'INSERT INTO utilisateur
                       (email, prenom, nom, mot_de_passe_hash, role, email_verifie_le, approuve_le, cree_le)
                     VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())
                     ON DUPLICATE KEY UPDATE id = id',
                    [$email, $firstName, $lastName, password_hash($password, PASSWORD_DEFAULT), $role],
                );
            }
        });

        $output->writeln('Les trois comptes de démonstration sont présents.');

        return Command::SUCCESS;
    }
}

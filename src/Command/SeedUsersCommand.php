<?php

namespace App\Command;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:seed-users', description: 'Créer les comptes de démonstration en développement')]
final class SeedUsersCommand extends Command
{
    public function __construct(private readonly Connection $connection)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $accounts = [
            ['florian.seitz@sae501.fr', 'Florian', 'SEITZ', 'ROLE_ENSEIGNANT'],
            ['daniels.soares@sae501.fr', 'Daniels', 'SOARES', 'ROLE_ENSEIGNANT'],
            ['admin@sae501.fr', 'Admin', 'Groupe 1', 'ROLE_ADMIN'],
        ];

        $this->connection->transactional(static function (Connection $connection) use ($accounts): void {
            foreach ($accounts as [$email, $firstName, $lastName, $role]) {
                $connection->executeStatement(
                    'INSERT INTO utilisateur
                       (email, prenom, nom, mot_de_passe_hash, role, email_verifie_le, approuve_le, cree_le)
                     VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())
                     ON DUPLICATE KEY UPDATE id = id',
                    [$email, $firstName, $lastName, password_hash('demo1234', PASSWORD_DEFAULT), $role],
                );
            }
        });

        $output->writeln('Les trois comptes de démonstration sont présents.');

        return Command::SUCCESS;
    }
}

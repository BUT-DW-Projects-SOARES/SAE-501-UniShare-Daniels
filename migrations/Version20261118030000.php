<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261118030000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conserver les finalisations de liens de compte à reprendre après SMTP';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS jeton_finalisation (
                jeton_id INT NOT NULL,
                envoye TINYINT(1) NOT NULL,
                disponible_le DATETIME NOT NULL,
                PRIMARY KEY (jeton_id),
                KEY idx_jeton_finalisation_disponible (disponible_le, jeton_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL
            ,
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE jeton_finalisation');
    }
}

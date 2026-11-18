<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261118050000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Conserver les liens de changement d’adresse avant leur remise au transport';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS changement_email_envoi (
                jeton_hash CHAR(64) NOT NULL,
                utilisateur_id INT NOT NULL,
                nouvelle_adresse VARCHAR(180) NOT NULL,
                expire_le DATETIME NOT NULL,
                PRIMARY KEY (jeton_hash),
                KEY ix_changement_email_envoi_user (utilisateur_id),
                KEY ix_changement_email_envoi_expire (expire_le),
                CONSTRAINT fk_changement_email_envoi_user FOREIGN KEY (utilisateur_id) REFERENCES utilisateur (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL
            ,
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE changement_email_envoi');
    }
}

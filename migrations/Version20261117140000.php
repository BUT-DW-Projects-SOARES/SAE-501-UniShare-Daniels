<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Stocker les photos, les préférences et les changements d’adresse';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE utilisateur ADD avatar MEDIUMBLOB DEFAULT NULL, ADD avatar_mime VARCHAR(30) DEFAULT NULL, ADD notifications_email TINYINT(1) NOT NULL DEFAULT 1',
        );
        $this->addSql(
            'CREATE TABLE changement_email (utilisateur_id INT NOT NULL PRIMARY KEY, nouvelle_adresse VARCHAR(180) NOT NULL, jeton_hash CHAR(64) NOT NULL UNIQUE, expire_le DATETIME NOT NULL, CONSTRAINT fk_changement_email_utilisateur FOREIGN KEY (utilisateur_id) REFERENCES utilisateur (id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE changement_email');
        $this->addSql('ALTER TABLE utilisateur DROP avatar, DROP avatar_mime, DROP notifications_email');
    }
}

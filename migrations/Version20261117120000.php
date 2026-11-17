<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajouter les notifications personnelles et les paramètres UniShare';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->ensureMySQLPlatform();

        $this->addSql(
            <<<'SQL'
            CREATE TABLE notification (
                id INT NOT NULL AUTO_INCREMENT,
                utilisateur_id INT NOT NULL,
                type VARCHAR(60) NOT NULL,
                contenu VARCHAR(500) NOT NULL,
                cree_le DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                lue_le DATETIME DEFAULT NULL,
                masquee_le DATETIME DEFAULT NULL,
                PRIMARY KEY (id),
                INDEX ix_notification_destinataire_non_lue (utilisateur_id, masquee_le, lue_le),
                CONSTRAINT fk_notification_utilisateur FOREIGN KEY (utilisateur_id) REFERENCES utilisateur (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL
            ,
        );

        $this->addSql(
            <<<'SQL'
            CREATE TABLE parametre (
                cle VARCHAR(80) NOT NULL,
                valeur VARCHAR(255) NOT NULL,
                PRIMARY KEY (cle)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL
            ,
        );
    }

    public function down(Schema $schema): void
    {
        $this->ensureMySQLPlatform();
        $this->addSql('DROP TABLE parametre');
        $this->addSql('DROP TABLE notification');
    }

    private function ensureMySQLPlatform(): void
    {
        $this->abortIf(
            !($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform),
            'Cette migration nécessite MariaDB ou MySQL.',
        );
    }
}

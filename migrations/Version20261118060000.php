<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261118060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mettre en file les courriels de covoiturage et borner leurs relances';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            <<<'SQL'
            CREATE TABLE IF NOT EXISTS ride_mail_outbox (
                notification_id INT NOT NULL,
                etat VARCHAR(10) NOT NULL,
                tentatives SMALLINT NOT NULL DEFAULT 0,
                debut_contenu SMALLINT NOT NULL DEFAULT 0,
                disponible_le DATETIME NOT NULL,
                cree_le DATETIME NOT NULL,
                commence_le DATETIME DEFAULT NULL,
                PRIMARY KEY (notification_id),
                KEY ix_ride_mail_due (etat, disponible_le, notification_id),
                KEY ix_ride_mail_started (etat, commence_le),
                KEY ix_ride_mail_expiry (cree_le),
                CONSTRAINT fk_ride_mail_notification FOREIGN KEY (notification_id) REFERENCES notification (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL
            ,
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE ride_mail_outbox');
    }
}

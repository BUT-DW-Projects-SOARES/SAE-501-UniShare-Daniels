<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajouter la préférence Push, les abonnements et la file transactionnelle';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE utilisateur ADD notifications_push TINYINT(1) DEFAULT 0 NOT NULL');
        $this->addSql(
            'CREATE TABLE push_subscription (id INT AUTO_INCREMENT NOT NULL, utilisateur_id INT NOT NULL, endpoint VARCHAR(2048) NOT NULL, endpoint_hash VARCHAR(64) NOT NULL, p256dh VARCHAR(87) NOT NULL, auth VARCHAR(22) NOT NULL, cree_le DATETIME NOT NULL, UNIQUE INDEX uq_push_endpoint (endpoint_hash), INDEX ix_push_user (utilisateur_id), PRIMARY KEY(id), CONSTRAINT fk_push_user FOREIGN KEY (utilisateur_id) REFERENCES utilisateur (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
        );
        $this->addSql(
            'CREATE TABLE push_outbox (id INT AUTO_INCREMENT NOT NULL, subscription_id INT NOT NULL, notification_id INT NOT NULL, tentatives SMALLINT DEFAULT 0 NOT NULL, disponible_le DATETIME NOT NULL, cree_le DATETIME NOT NULL, UNIQUE INDEX uq_push_delivery (subscription_id, notification_id), INDEX ix_push_due (disponible_le), INDEX ix_push_notification (notification_id), PRIMARY KEY(id), CONSTRAINT fk_push_subscription FOREIGN KEY (subscription_id) REFERENCES push_subscription (id) ON DELETE CASCADE, CONSTRAINT fk_push_notification FOREIGN KEY (notification_id) REFERENCES notification (id) ON DELETE CASCADE) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE push_outbox');
        $this->addSql('DROP TABLE push_subscription');
        $this->addSql('ALTER TABLE utilisateur DROP notifications_push');
    }
}

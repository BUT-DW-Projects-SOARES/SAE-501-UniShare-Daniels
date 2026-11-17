<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Identifier l’auteur des notifications pour leur anonymisation';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE notification ADD acteur_id INT DEFAULT NULL, ADD INDEX ix_notification_acteur (acteur_id), ADD CONSTRAINT fk_notification_acteur FOREIGN KEY (acteur_id) REFERENCES utilisateur (id) ON DELETE SET NULL',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE notification DROP FOREIGN KEY fk_notification_acteur, DROP INDEX ix_notification_acteur, DROP acteur_id',
        );
    }
}

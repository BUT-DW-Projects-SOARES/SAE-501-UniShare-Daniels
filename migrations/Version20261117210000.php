<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Planifier équitablement les tentatives de synchronisation ADE';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE calendrier_ade ADD COLUMN IF NOT EXISTS derniere_tentative_le DATETIME DEFAULT NULL',
        );
        $this->addSql(
            'CREATE INDEX IF NOT EXISTS ix_calendrier_ade_tentative ON calendrier_ade (derniere_tentative_le)',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX ix_calendrier_ade_tentative ON calendrier_ade');
        $this->addSql('ALTER TABLE calendrier_ade DROP derniere_tentative_le');
    }
}

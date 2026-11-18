<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Associer les propositions aller et retour';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE trajet ADD COLUMN IF NOT EXISTS groupe_aller_retour VARCHAR(32) DEFAULT NULL');
        $this->addSql('CREATE INDEX IF NOT EXISTS ix_trajet_groupe_aller_retour ON trajet (groupe_aller_retour)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX ix_trajet_groupe_aller_retour ON trajet');
        $this->addSql('ALTER TABLE trajet DROP groupe_aller_retour');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261126100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Garder une place pour une invitation de covoiturage jusqu’à la réponse';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE reservation DROP CONSTRAINT chk_reservation_1,
            ADD CONSTRAINT chk_reservation_1 CHECK (
                (statut IN ('active', 'invitee') AND annule_le IS NULL) OR
                (statut IN ('annulee', 'refusee') AND annule_le IS NOT NULL)
            )");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE reservation SET statut = 'annulee', annule_le = COALESCE(annule_le, UTC_TIMESTAMP())
            WHERE statut IN ('invitee', 'refusee')");
        $this->addSql("ALTER TABLE reservation DROP CONSTRAINT chk_reservation_1,
            ADD CONSTRAINT chk_reservation_1 CHECK (
                (statut = 'active' AND annule_le IS NULL) OR (statut = 'annulee' AND annule_le IS NOT NULL)
            )");
    }
}

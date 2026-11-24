<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mémoriser la date de nettoyage de l’historique personnel des trajets';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE utilisateur ADD COLUMN IF NOT EXISTS historique_trajets_masque_jusqua DATETIME DEFAULT NULL',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE utilisateur DROP COLUMN IF EXISTS historique_trajets_masque_jusqua');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Porter à quatre heures l’attente conseillée par défaut dans chaque sens';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE utilisateur ALTER COLUMN attente_max_aller SET DEFAULT 240, ALTER COLUMN attente_max_retour SET DEFAULT 240',
        );
        $this->addSql('UPDATE utilisateur SET attente_max_aller = 240 WHERE attente_max_aller = 120');
        $this->addSql('UPDATE utilisateur SET attente_max_retour = 240 WHERE attente_max_retour = 120');
    }

    public function down(Schema $schema): void
    {
        // Les choix personnels de quatre heures ne se distinguent pas des valeurs migrées.
        $this->addSql(
            'ALTER TABLE utilisateur ALTER COLUMN attente_max_aller SET DEFAULT 120, ALTER COLUMN attente_max_retour SET DEFAULT 120',
        );
    }
}

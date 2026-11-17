<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajouter les attentes maximales conseillées par sens';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE utilisateur ADD attente_max_aller INT DEFAULT 120 NOT NULL, ADD attente_max_retour INT DEFAULT 120 NOT NULL, ADD CONSTRAINT chk_utilisateur_attente_aller CHECK (attente_max_aller BETWEEN 15 AND 240), ADD CONSTRAINT chk_utilisateur_attente_retour CHECK (attente_max_retour BETWEEN 15 AND 240)',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE utilisateur DROP CONSTRAINT chk_utilisateur_attente_aller, DROP CONSTRAINT chk_utilisateur_attente_retour, DROP attente_max_aller, DROP attente_max_retour',
        );
    }
}

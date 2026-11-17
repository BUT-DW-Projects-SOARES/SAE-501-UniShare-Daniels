<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajouter le lieu du signalement facultatif, IUT ou Rotonde P+R';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE utilisateur ADD presence_lieu VARCHAR(10) DEFAULT NULL');
        $this->addSql("UPDATE utilisateur SET presence_lieu = 'iut' WHERE presence_iut_jusqua IS NOT NULL");
        $this->addSql(
            "ALTER TABLE utilisateur ADD CONSTRAINT chk_utilisateur_presence_lieu CHECK (presence_lieu IS NULL OR presence_lieu IN ('iut', 'rotonde'))",
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE utilisateur SET presence_iut_jusqua = NULL WHERE presence_lieu = 'rotonde'");
        $this->addSql('ALTER TABLE utilisateur DROP CONSTRAINT chk_utilisateur_presence_lieu, DROP presence_lieu');
    }
}

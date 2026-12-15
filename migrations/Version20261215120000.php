<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Distinguer les trajets gérés par un passager avec conducteur externe';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE trajet ADD conducteur_externe TINYINT(1) DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            (bool) $this->connection->fetchOne('SELECT 1 FROM trajet WHERE conducteur_externe = 1 LIMIT 1'),
            'Des trajets ont un conducteur externe.',
        );
        $this->addSql('ALTER TABLE trajet DROP conducteur_externe');
    }
}

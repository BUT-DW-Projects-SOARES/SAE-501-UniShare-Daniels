<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261118040000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Journaliser les intentions SMTP avant l’envoi des liens de compte';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE jeton_finalisation
             MODIFY envoye TINYINT(1) DEFAULT NULL,
             ADD COLUMN IF NOT EXISTS cree_le DATETIME DEFAULT NULL',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM jeton_finalisation WHERE envoye IS NULL');
        $this->addSql('ALTER TABLE jeton_finalisation MODIFY envoye TINYINT(1) NOT NULL, DROP cree_le');
    }
}

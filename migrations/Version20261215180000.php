<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Identifier la personne qui a rédigé la note de trajet';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE trajet ADD auteur_note_id INT DEFAULT NULL, ADD INDEX fk_trajet_auteur_note (auteur_note_id), ADD CONSTRAINT fk_trajet_auteur_note FOREIGN KEY (auteur_note_id) REFERENCES utilisateur (id)',
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE trajet DROP FOREIGN KEY fk_trajet_auteur_note, DROP auteur_note_id');
    }
}

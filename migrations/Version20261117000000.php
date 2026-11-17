<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261117000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Créer le schéma initial UniShare';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->ensureMySQLPlatform();

        $this->addSql(
            <<<'SQL'
            CREATE TABLE utilisateur (
                id INT NOT NULL AUTO_INCREMENT,
                email VARCHAR(180) NOT NULL,
                prenom VARCHAR(100) NOT NULL,
                nom VARCHAR(100) NOT NULL,
                mot_de_passe_hash VARCHAR(255) NOT NULL,
                role VARCHAR(20) NOT NULL,
                email_verifie_le DATETIME DEFAULT NULL,
                approuve_le DATETIME DEFAULT NULL,
                suspendu_le DATETIME DEFAULT NULL,
                cree_le DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_utilisateur_email (email),
                CONSTRAINT chk_utilisateur_1 CHECK (role IN ('ROLE_ENSEIGNANT', 'ROLE_ADMIN')),
                CONSTRAINT chk_utilisateur_2 CHECK (approuve_le IS NULL OR email_verifie_le IS NOT NULL)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL
            ,
        );

        $this->addSql(
            <<<'SQL'
            CREATE TABLE jeton_compte (
                id INT NOT NULL AUTO_INCREMENT,
                utilisateur_id INT NOT NULL,
                type VARCHAR(20) NOT NULL,
                jeton_hash CHAR(64) NOT NULL,
                expire_le DATETIME NOT NULL,
                utilise_le DATETIME DEFAULT NULL,
                PRIMARY KEY (id),
                CONSTRAINT fk_jeton_compte_utilisateur_id FOREIGN KEY (utilisateur_id) REFERENCES utilisateur (id) ON DELETE CASCADE,
                UNIQUE KEY uq_jeton_compte_jeton_hash (jeton_hash),
                CONSTRAINT chk_jeton_compte_1 CHECK (type IN ('validation_email', 'reinitialisation'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL
            ,
        );

        $this->addSql(
            <<<'SQL'
            CREATE TABLE calendrier_ade (
                id INT NOT NULL AUTO_INCREMENT,
                utilisateur_id INT NOT NULL,
                url_ical_chiffree TEXT NOT NULL,
                derniere_reussite_le DATETIME DEFAULT NULL,
                statut_sync VARCHAR(20) NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_calendrier_ade_utilisateur_id (utilisateur_id),
                CONSTRAINT fk_calendrier_ade_utilisateur_id FOREIGN KEY (utilisateur_id) REFERENCES utilisateur (id) ON DELETE CASCADE,
                CONSTRAINT chk_calendrier_ade_1 CHECK (statut_sync IN ('en_attente', 'reussi', 'echec'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL
            ,
        );

        $this->addSql(
            <<<'SQL'
            CREATE TABLE creneau_cours (
                id INT NOT NULL AUTO_INCREMENT,
                calendrier_id INT NOT NULL,
                uid_ical VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
                identifiant_occurrence VARCHAR(100) COLLATE utf8mb4_bin NOT NULL,
                date_locale DATE NOT NULL,
                debut_utc DATETIME NOT NULL,
                fin_utc DATETIME NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT fk_creneau_cours_calendrier_id FOREIGN KEY (calendrier_id) REFERENCES calendrier_ade (id) ON DELETE CASCADE,
                UNIQUE KEY uq_creneau_occurrence (calendrier_id, uid_ical, identifiant_occurrence),
                KEY ix_creneau_date (date_locale),
                CONSTRAINT chk_creneau_cours_1 CHECK (fin_utc > debut_utc)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL
            ,
        );

        $this->addSql(
            <<<'SQL'
            CREATE TABLE trajet (
                id INT NOT NULL AUTO_INCREMENT,
                conducteur_id INT NOT NULL,
                date_locale DATE NOT NULL,
                sens VARCHAR(10) NOT NULL,
                heure_depart TIME NOT NULL,
                capacite SMALLINT NOT NULL,
                statut VARCHAR(20) NOT NULL,
                PRIMARY KEY (id),
                CONSTRAINT fk_trajet_conducteur_id FOREIGN KEY (conducteur_id) REFERENCES utilisateur (id) ON DELETE RESTRICT,
                KEY ix_trajet_date_sens_statut (date_locale, sens, statut),
                CONSTRAINT chk_trajet_1 CHECK (sens IN ('aller', 'retour')),
                CONSTRAINT chk_trajet_2 CHECK (capacite > 0),
                CONSTRAINT chk_trajet_3 CHECK (statut IN ('ouvert', 'annule'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL
            ,
        );

        $this->addSql(
            <<<'SQL'
            CREATE TABLE reservation (
                id INT NOT NULL AUTO_INCREMENT,
                trajet_id INT NOT NULL,
                passager_id INT NOT NULL,
                statut VARCHAR(20) NOT NULL,
                reserve_le DATETIME NOT NULL,
                annule_le DATETIME DEFAULT NULL,
                PRIMARY KEY (id),
                CONSTRAINT fk_reservation_trajet_id FOREIGN KEY (trajet_id) REFERENCES trajet (id) ON DELETE RESTRICT,
                CONSTRAINT fk_reservation_passager_id FOREIGN KEY (passager_id) REFERENCES utilisateur (id) ON DELETE RESTRICT,
                UNIQUE KEY uq_reservation_equipage (trajet_id, passager_id),
                KEY ix_reservation_statut (trajet_id, statut),
                CONSTRAINT chk_reservation_1 CHECK ((statut = 'active' AND annule_le IS NULL) OR (statut = 'annulee' AND annule_le IS NOT NULL))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL
            ,
        );
    }

    public function down(Schema $schema): void
    {
        $this->ensureMySQLPlatform();

        $this->addSql('DROP TABLE reservation');
        $this->addSql('DROP TABLE trajet');
        $this->addSql('DROP TABLE creneau_cours');
        $this->addSql('DROP TABLE calendrier_ade');
        $this->addSql('DROP TABLE jeton_compte');
        $this->addSql('DROP TABLE utilisateur');
    }

    private function ensureMySQLPlatform(): void
    {
        $this->abortIf(
            !($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform),
            'Cette migration nécessite MariaDB ou MySQL.',
        );
    }
}

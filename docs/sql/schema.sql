-- UniShare - Schéma MariaDB généré depuis les migrations.
-- Utiliser ce fichier sur une base vide en alternative aux migrations.

CREATE TABLE `utilisateur` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `email` varchar(180) NOT NULL,
    `ade_identifiant` varchar(100) DEFAULT NULL,
    `prenom` varchar(100) NOT NULL,
    `nom` varchar(100) NOT NULL,
    `mot_de_passe_hash` varchar(255) NOT NULL,
    `role` varchar(20) NOT NULL,
    `email_verifie_le` datetime DEFAULT NULL,
    `approuve_le` datetime DEFAULT NULL,
    `suspendu_le` datetime DEFAULT NULL,
    `cree_le` datetime NOT NULL,
    `avatar` mediumblob DEFAULT NULL,
    `avatar_mime` varchar(30) DEFAULT NULL,
    `notifications_email` tinyint(1) NOT NULL DEFAULT 1,
    `anonymise_le` datetime DEFAULT NULL,
    `theme_preference` varchar(10) DEFAULT NULL,
    `presence_iut_jusqua` datetime DEFAULT NULL,
    `presence_lieu` varchar(10) DEFAULT NULL,
    `notifications_push` tinyint(1) NOT NULL DEFAULT 0,
    `attente_max_aller` int(11) NOT NULL DEFAULT 240,
    `attente_max_retour` int(11) NOT NULL DEFAULT 240,
    `historique_trajets_masque_jusqua` datetime DEFAULT NULL,
    `notifications_site` tinyint(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_utilisateur_email` (`email`),
    CONSTRAINT `chk_utilisateur_1` CHECK (`role` in ('ROLE_ENSEIGNANT','ROLE_ADMIN')),
    CONSTRAINT `chk_utilisateur_2` CHECK (`approuve_le` is null or `email_verifie_le` is not null),
    CONSTRAINT `chk_utilisateur_presence_lieu` CHECK (`presence_lieu` is null or `presence_lieu` in ('iut','rotonde')),
    CONSTRAINT `chk_utilisateur_attente_aller` CHECK (`attente_max_aller` between 15 and 240),
    CONSTRAINT `chk_utilisateur_attente_retour` CHECK (`attente_max_retour` between 15 and 240)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `parametre` (
    `cle` varchar(80) NOT NULL,
    `valeur` varchar(255) NOT NULL,
    PRIMARY KEY (`cle`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `calendrier_ade` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `utilisateur_id` int(11) NOT NULL,
    `url_ical_chiffree` text NOT NULL,
    `derniere_reussite_le` datetime DEFAULT NULL,
    `statut_sync` varchar(20) NOT NULL,
    `derniere_tentative_le` datetime DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_calendrier_ade_utilisateur_id` (`utilisateur_id`),
    KEY `ix_calendrier_ade_tentative` (`derniere_tentative_le`),
    CONSTRAINT `fk_calendrier_ade_utilisateur_id` FOREIGN KEY (`utilisateur_id`) REFERENCES `utilisateur` (`id`) ON DELETE CASCADE,
    CONSTRAINT `chk_calendrier_ade_1` CHECK (`statut_sync` in ('en_attente','reussi','echec'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `creneau_cours` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `calendrier_id` int(11) NOT NULL,
    `uid_ical` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `identifiant_occurrence` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    `date_locale` date NOT NULL,
    `debut_utc` datetime NOT NULL,
    `fin_utc` datetime NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_creneau_occurrence` (`calendrier_id`,`uid_ical`,`identifiant_occurrence`),
    KEY `ix_creneau_date` (`date_locale`),
    CONSTRAINT `fk_creneau_cours_calendrier_id` FOREIGN KEY (`calendrier_id`) REFERENCES `calendrier_ade` (`id`) ON DELETE CASCADE,
    CONSTRAINT `chk_creneau_cours_1` CHECK (`fin_utc` > `debut_utc`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `trajet` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `conducteur_id` int(11) NOT NULL,
    `date_locale` date NOT NULL,
    `sens` varchar(10) NOT NULL,
    `heure_depart` time NOT NULL,
    `capacite` smallint(6) NOT NULL,
    `statut` varchar(20) NOT NULL,
    `groupe_aller_retour` varchar(32) DEFAULT NULL,
    `note` varchar(300) DEFAULT NULL,
    `auteur_note_id` int(11) DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `fk_trajet_auteur_note` (`auteur_note_id`),
    KEY `fk_trajet_conducteur_id` (`conducteur_id`),
    KEY `ix_trajet_date_sens_statut` (`date_locale`,`sens`,`statut`),
    KEY `ix_trajet_groupe_aller_retour` (`groupe_aller_retour`),
    CONSTRAINT `fk_trajet_auteur_note` FOREIGN KEY (`auteur_note_id`) REFERENCES `utilisateur` (`id`),
    CONSTRAINT `fk_trajet_conducteur_id` FOREIGN KEY (`conducteur_id`) REFERENCES `utilisateur` (`id`),
    CONSTRAINT `chk_trajet_1` CHECK (`sens` in ('aller','retour')),
    CONSTRAINT `chk_trajet_2` CHECK (`capacite` > 0),
    CONSTRAINT `chk_trajet_3` CHECK (`statut` in ('ouvert','annule'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `reservation` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `trajet_id` int(11) NOT NULL,
    `passager_id` int(11) NOT NULL,
    `statut` varchar(20) NOT NULL,
    `reserve_le` datetime NOT NULL,
    `annule_le` datetime DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_reservation_equipage` (`trajet_id`,`passager_id`),
    KEY `fk_reservation_passager_id` (`passager_id`),
    KEY `ix_reservation_statut` (`trajet_id`,`statut`),
    CONSTRAINT `fk_reservation_passager_id` FOREIGN KEY (`passager_id`) REFERENCES `utilisateur` (`id`),
    CONSTRAINT `fk_reservation_trajet_id` FOREIGN KEY (`trajet_id`) REFERENCES `trajet` (`id`),
    CONSTRAINT `chk_reservation_1` CHECK (`statut` in ('active','invitee') and `annule_le` is null or `statut` in ('annulee','refusee') and `annule_le` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `notification` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `utilisateur_id` int(11) NOT NULL,
    `type` varchar(60) NOT NULL,
    `contenu` varchar(500) NOT NULL,
    `cree_le` datetime NOT NULL DEFAULT current_timestamp(),
    `lue_le` datetime DEFAULT NULL,
    `masquee_le` datetime DEFAULT NULL,
    `acteur_id` int(11) DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `ix_notification_destinataire_non_lue` (`utilisateur_id`,`masquee_le`,`lue_le`),
    KEY `ix_notification_acteur` (`acteur_id`),
    CONSTRAINT `fk_notification_acteur` FOREIGN KEY (`acteur_id`) REFERENCES `utilisateur` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_notification_utilisateur` FOREIGN KEY (`utilisateur_id`) REFERENCES `utilisateur` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `changement_email` (
    `utilisateur_id` int(11) NOT NULL,
    `nouvelle_adresse` varchar(180) NOT NULL,
    `jeton_hash` char(64) NOT NULL,
    `expire_le` datetime NOT NULL,
    PRIMARY KEY (`utilisateur_id`),
    UNIQUE KEY `jeton_hash` (`jeton_hash`),
    CONSTRAINT `fk_changement_email_utilisateur` FOREIGN KEY (`utilisateur_id`) REFERENCES `utilisateur` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `changement_email_envoi` (
    `jeton_hash` char(64) NOT NULL,
    `utilisateur_id` int(11) NOT NULL,
    `nouvelle_adresse` varchar(180) NOT NULL,
    `expire_le` datetime NOT NULL,
    PRIMARY KEY (`jeton_hash`),
    KEY `ix_changement_email_envoi_user` (`utilisateur_id`),
    KEY `ix_changement_email_envoi_expire` (`expire_le`),
    CONSTRAINT `fk_changement_email_envoi_user` FOREIGN KEY (`utilisateur_id`) REFERENCES `utilisateur` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `jeton_compte` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `utilisateur_id` int(11) NOT NULL,
    `type` varchar(20) NOT NULL,
    `jeton_hash` char(64) NOT NULL,
    `expire_le` datetime NOT NULL,
    `utilise_le` datetime DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_jeton_compte_jeton_hash` (`jeton_hash`),
    KEY `fk_jeton_compte_utilisateur_id` (`utilisateur_id`),
    CONSTRAINT `fk_jeton_compte_utilisateur_id` FOREIGN KEY (`utilisateur_id`) REFERENCES `utilisateur` (`id`) ON DELETE CASCADE,
    CONSTRAINT `chk_jeton_compte_1` CHECK (`type` in ('validation_email','reinitialisation'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `jeton_finalisation` (
    `jeton_id` int(11) NOT NULL,
    `envoye` tinyint(1) DEFAULT NULL,
    `disponible_le` datetime NOT NULL,
    `cree_le` datetime DEFAULT NULL,
    PRIMARY KEY (`jeton_id`),
    KEY `idx_jeton_finalisation_disponible` (`disponible_le`,`jeton_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `push_subscription` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `utilisateur_id` int(11) NOT NULL,
    `endpoint` varchar(2048) NOT NULL,
    `endpoint_hash` varchar(64) NOT NULL,
    `p256dh` varchar(87) NOT NULL,
    `auth` varchar(22) NOT NULL,
    `cree_le` datetime NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_push_endpoint` (`endpoint_hash`),
    KEY `ix_push_user` (`utilisateur_id`),
    CONSTRAINT `fk_push_user` FOREIGN KEY (`utilisateur_id`) REFERENCES `utilisateur` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `push_outbox` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `subscription_id` int(11) NOT NULL,
    `notification_id` int(11) NOT NULL,
    `tentatives` smallint(6) NOT NULL DEFAULT 0,
    `disponible_le` datetime NOT NULL,
    `cree_le` datetime NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_push_delivery` (`subscription_id`,`notification_id`),
    KEY `ix_push_due` (`disponible_le`),
    KEY `ix_push_notification` (`notification_id`),
    CONSTRAINT `fk_push_notification` FOREIGN KEY (`notification_id`) REFERENCES `notification` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_push_subscription` FOREIGN KEY (`subscription_id`) REFERENCES `push_subscription` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ride_mail_outbox` (
    `notification_id` int(11) NOT NULL,
    `etat` varchar(10) NOT NULL,
    `tentatives` smallint(6) NOT NULL DEFAULT 0,
    `debut_contenu` smallint(6) NOT NULL DEFAULT 0,
    `disponible_le` datetime NOT NULL,
    `cree_le` datetime NOT NULL,
    `commence_le` datetime DEFAULT NULL,
    PRIMARY KEY (`notification_id`),
    KEY `ix_ride_mail_due` (`etat`,`disponible_le`,`notification_id`),
    KEY `ix_ride_mail_started` (`etat`,`commence_le`),
    KEY `ix_ride_mail_expiry` (`cree_le`),
    CONSTRAINT `fk_ride_mail_notification` FOREIGN KEY (`notification_id`) REFERENCES `notification` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

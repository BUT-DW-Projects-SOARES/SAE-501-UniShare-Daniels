<?php

namespace App\Service\Admin;

use App\Security\User;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use App\Service\Persistence\OrmStore;

/** Lit les indicateurs agrégés du tableau de bord. */
final class AdminDashboardService
{
    private readonly Connection $connection;

    public function __construct(private readonly OrmStore $orm)
    {
        $this->connection = $orm->connection();
    }

    public function dashboard(?\DateTimeImmutable $now = null): array
    {
        return $this->connection->fetchAssociative(
            <<<'SQL'
            WITH comptes_visibles AS (
                SELECT * FROM utilisateur
                WHERE ? OR (email NOT IN (?) AND email NOT LIKE ?)
            )
            SELECT
                (SELECT COUNT(*) FROM comptes_visibles) AS comptes_total,
                (SELECT COUNT(*) FROM comptes_visibles WHERE suspendu_le IS NOT NULL AND anonymise_le IS NULL) AS comptes_suspendus,
                (SELECT COUNT(*) FROM comptes_visibles WHERE anonymise_le IS NOT NULL) AS comptes_supprimes,
                (SELECT COUNT(*) FROM comptes_visibles WHERE email_verifie_le IS NULL AND suspendu_le IS NULL) AS email_a_verifier,
                (SELECT COUNT(*) FROM trajet) AS trajets_total,
                (SELECT COUNT(*) FROM trajet WHERE statut = 'annule') AS trajets_annules,
                (SELECT COUNT(*) FROM reservation WHERE statut = 'active') AS reservations_actives,
                (SELECT COUNT(*) FROM notification WHERE lue_le IS NULL AND masquee_le IS NULL) AS notifications_non_lues,
                (SELECT COUNT(*) FROM calendrier_ade WHERE url_ical_chiffree <> '') AS calendriers_total,
                (SELECT MAX(derniere_reussite_le) FROM calendrier_ade WHERE url_ical_chiffree <> '') AS derniere_sync,
                (SELECT COUNT(*) FROM comptes_visibles
                 WHERE email_verifie_le IS NOT NULL AND approuve_le IS NOT NULL AND suspendu_le IS NULL) AS comptes_actifs,
                (SELECT COUNT(*) FROM comptes_visibles
                 WHERE email_verifie_le IS NOT NULL AND approuve_le IS NULL AND suspendu_le IS NULL) AS a_approuver,
                (SELECT COUNT(*) FROM trajet WHERE statut = 'ouvert' AND CONCAT(date_locale, ' ', heure_depart) >= ?) AS trajets_a_venir,
                (SELECT COUNT(*) FROM calendrier_ade WHERE url_ical_chiffree <> '' AND statut_sync = 'echec') AS erreurs_ade,
                (SELECT COUNT(*) FROM notification) AS notifications
            SQL
            ,
            [
                $this->examplesEnabled(),
                User::DEMO_TEACHER_ADDRESSES,
                '%@' . User::DEMO_FIXTURE_DOMAIN,
                ($now ?? new \DateTimeImmutable('now'))
                    ->setTimezone(new \DateTimeZone('Europe/Paris'))
                    ->format('Y-m-d H:i:s'),
            ],
            [ParameterType::BOOLEAN, ArrayParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );
    }

    public function examplesEnabled(): bool
    {
        return (bool) $this->connection->fetchOne(
            "SELECT EXISTS(SELECT 1 FROM parametre WHERE cle = 'demo_trajets')
             OR EXISTS(SELECT 1 FROM creneau_cours WHERE uid_ical LIKE 'unishare-demo-%')",
        );
    }
}

<?php

namespace App\Service\Covoiturage;

use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/** Calcule les chiffres du groupe et l’historique des trajets du compte connecté. */
final class RideStatistics
{
    public function __construct(private readonly Connection $database) {}

    public function report(DateTimeImmutable $month, DateTimeImmutable $now, int $userId, bool $includeHistory): array
    {
        $year = $month->format('Y');
        $monthKey = $month->format('Y-m');
        $rows = $this->database->fetchAllAssociative(
            "SELECT t.id, t.date_locale, t.heure_depart, t.sens, t.conducteur_id,
                COUNT(r.id) + 1 AS occupants,
                MAX(CASE WHEN r.passager_id = ? THEN 1 ELSE 0 END) AS participates
             FROM trajet t JOIN reservation r ON r.trajet_id = t.id AND r.statut = 'active'
             WHERE t.statut = 'ouvert' AND t.date_locale BETWEEN ? AND ?
             GROUP BY t.id, t.date_locale, t.heure_depart, t.sens, t.conducteur_id
             ORDER BY t.date_locale DESC, t.heure_depart DESC, t.id DESC",
            [$userId, $year . '-01-01', min($year . '-12-31', $now->format('Y-m-d'))],
        );

        $counts = array_fill_keys(
            ['generalMonth', 'generalYear', 'personalMonth', 'personalYear'],
            [
                'rides' => 0,
                'days' => [],
                'occupants' => 0,
            ],
        );
        $history = [];
        $generalSeries = $personalSeries = array_fill(0, 12, 0);
        $duration = new DateInterval('PT' . RideService::ESTIMATED_TRAVEL_MINUTES . 'M');
        foreach ($rows as $row) {
            $departure = RideService::departure($row['date_locale'], $row['heure_depart']);
            if ($departure === null || $departure->add($duration) > $now) {
                continue;
            }

            $index = (int) $departure->format('n') - 1;
            ++$generalSeries[$index];
            $inMonth = str_starts_with($row['date_locale'], $monthKey);
            $personal = (int) $row['conducteur_id'] === $userId || (bool) $row['participates'];
            $keys = ['generalYear'];
            if ($inMonth) {
                $keys[] = 'generalMonth';
            }
            if ($personal) {
                ++$personalSeries[$index];
                $keys[] = 'personalYear';
                if ($inMonth) {
                    $keys[] = 'personalMonth';
                    if ($includeHistory) {
                        $history[(int) $row['id']] = $row + ['companions' => []];
                    }
                }
            }
            foreach ($keys as $key) {
                ++$counts[$key]['rides'];
                $counts[$key]['days'][$row['date_locale']] = true;
                $counts[$key]['occupants'] += (int) $row['occupants'];
            }
        }

        if ($history) {
            $this->addCompanions($history, $userId);
        }
        foreach ($counts as &$count) {
            $count['days'] = count($count['days']);
            $count['averageOccupants'] = $count['rides'] ? $count['occupants'] / $count['rides'] : null;
        }
        unset($count);
        return $counts + compact('history', 'generalSeries', 'personalSeries');
    }

    private function addCompanions(array &$history, int $userId): void
    {
        $ids = array_keys($history);
        $companions = $this->database->fetchAllAssociative(
            "SELECT members.trajet_id, u.prenom, u.nom
             FROM (
                 SELECT id AS trajet_id, conducteur_id AS utilisateur_id FROM trajet WHERE id IN (?)
                 UNION ALL
                 SELECT trajet_id, passager_id FROM reservation WHERE trajet_id IN (?) AND statut = 'active'
             ) members JOIN utilisateur u ON u.id = members.utilisateur_id
             WHERE u.id <> ? AND u.anonymise_le IS NULL
             ORDER BY u.nom, u.prenom, u.id",
            [$ids, $ids, $userId],
            [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER],
        );
        foreach ($companions as $companion) {
            $history[$companion['trajet_id']]['companions'][] = $companion['prenom'] . ' ' . $companion['nom'];
        }
    }
}

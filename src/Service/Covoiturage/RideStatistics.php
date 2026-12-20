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
        // Un même instantané pour les totaux et le détail, même en cas de suppression simultanée.
        if ($includeHistory) {
            return $this->database->transactional(fn() => $this->readReport($month, $now, $userId, true));
        }
        return $this->readReport($month, $now, $userId, false);
    }

    private function readReport(
        DateTimeImmutable $month,
        DateTimeImmutable $now,
        int $userId,
        bool $includeHistory,
    ): array {
        $year = $month->format('Y');
        $selected = (int) $month->format('n') - 1;
        [$finished, $params] = $this->finishedDepartures($year, $now);
        $rides = "SELECT t.id, t.date_locale, t.heure_depart, t.sens, t.conducteur_id,
                    COUNT(r.id) + 1 AS occupants,
                    MAX(CASE WHEN r.passager_id = :passenger THEN 1 ELSE 0 END) AS participates
                 FROM trajet t JOIN reservation r ON r.trajet_id = t.id AND r.statut = 'active'
                 WHERE t.statut = 'ouvert' AND $finished
                 GROUP BY t.id, t.date_locale, t.heure_depart, t.sens, t.conducteur_id";
        $params += ['passenger' => $userId, 'driver' => $userId];
        $personal = 'conducteur_id = :driver OR participates = 1';
        $months = $this->database->fetchAllAssociative(
            "SELECT MONTH(date_locale) AS period,
                    COUNT(*) AS general_rides, COUNT(DISTINCT date_locale) AS general_days,
                    SUM(occupants) AS general_occupants,
                    SUM(mine) AS personal_rides, COUNT(DISTINCT CASE WHEN mine THEN date_locale END) AS personal_days,
                    SUM(CASE WHEN mine THEN occupants ELSE 0 END) AS personal_occupants
             FROM (SELECT trips.*, ($personal) AS mine FROM ($rides) trips) totals
             GROUP BY MONTH(date_locale)",
            $params,
        );

        $counts = array_fill_keys(
            ['generalMonth', 'generalYear', 'personalMonth', 'personalYear'],
            ['rides' => 0, 'days' => 0, 'occupants' => 0],
        );
        $series = ['general' => array_fill(0, 12, 0), 'personal' => array_fill(0, 12, 0)];
        foreach ($months as $row) {
            $index = (int) $row['period'] - 1;
            foreach (['general', 'personal'] as $scope) {
                $series[$scope][$index] = (int) $row[$scope . '_rides'];
                foreach (['rides', 'days', 'occupants'] as $metric) {
                    $value = (int) $row[$scope . '_' . $metric];
                    $counts[$scope . 'Year'][$metric] += $value;
                    if ($index === $selected) {
                        $counts[$scope . 'Month'][$metric] = $value;
                    }
                }
            }
        }
        foreach ($counts as &$count) {
            $count['averageOccupants'] = $count['rides'] ? $count['occupants'] / $count['rides'] : null;
        }
        unset($count);

        $history = [];
        if ($includeHistory && $counts['personalMonth']['rides']) {
            $params['first'] = $month->format('Y-m-01');
            $params['last'] = $month->format('Y-m-t');
            $rows = $this->database->fetchAllAssociative(
                "$rides HAVING ($personal)
                 ORDER BY date_locale DESC, heure_depart DESC, id DESC",
                $params,
            );
            foreach ($rows as $row) {
                $history[(int) $row['id']] = $row + ['companions' => []];
            }
            if ($history) {
                $this->addCompanions($history, $userId);
            }
        }
        return $counts + [
            'history' => $history,
            'generalSeries' => $series['general'],
            'personalSeries' => $series['personal'],
        ];
    }

    private function finishedDepartures(string $year, DateTimeImmutable $now): array
    {
        $zone = new \DateTimeZone('Europe/Paris');
        $cutoff = $now->setTimezone($zone)->sub(new DateInterval('PT' . RideService::ESTIMATED_TRAVEL_MINUTES . 'M'));
        $start = new DateTimeImmutable($year . '-01-01', $zone);
        $params = ['first' => $year . '-01-01', 'last' => min($year . '-12-31', $cutoff->format('Y-m-d'))];
        $sql = 't.date_locale BETWEEN :first AND :last AND t.heure_depart BETWEEN \'00:00:00\' AND \'23:59:59\'';
        $offset = $start->getOffset();
        foreach (
            $zone->getTransitions($start->getTimestamp(), $start->modify('+1 year')->getTimestamp())
            as $index => $transition
        ) {
            $delta = $transition['offset'] - $offset;
            $offset = $transition['offset'];
            $change = $transition['ts'];
            if ($delta > 0) {
                // Une année peut comporter plusieurs sauts d'heure, comme en 1940.
                $sql .= " AND TIMESTAMP(t.date_locale, t.heure_depart) NOT BETWEEN :gapStart$index AND :gapEnd$index";
                $params['gapStart' . $index] = gmdate('Y-m-d H:i:s', $change + $offset - $delta);
                $params['gapEnd' . $index] = gmdate('Y-m-d H:i:s', $change + $offset - 1);
            } elseif ($delta < 0 && $cutoff->getTimestamp() >= $change + $delta && $cutoff->getTimestamp() < $change) {
                // RideRules interprète l'heure répétée en hiver, après la première occurrence.
                $cutoff = $cutoff->setTimestamp($change + $delta - 1);
            }
        }
        $params['cutoff'] = $cutoff->format('Y-m-d H:i:s');
        return [$sql . ' AND TIMESTAMP(t.date_locale, t.heure_depart) <= :cutoff', $params];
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

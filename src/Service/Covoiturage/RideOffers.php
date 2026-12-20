<?php

namespace App\Service\Covoiturage;

use App\Service\Common\HistoryPage;
use DateInterval;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ArrayParameterType;

final class RideOffers
{
    public const ESTIMATED_TRAVEL_MINUTES = 35;

    public function __construct(
        private readonly Connection $database,
        private readonly RidePresence $presence,
        private readonly RideRules $rules,
    ) {}

    private function publicOffers(string $start, string $end, ?int $viewer = null): array
    {
        $columns = "t.id, t.conducteur_id, t.date_locale, t.sens, t.heure_depart,
              (SELECT COUNT(*) FROM reservation r WHERE r.trajet_id = t.id AND r.statut = 'invitee') AS pending_count";
        $join = '';
        if ($viewer !== null) {
            $columns = "t.*, paired.id AS associated_id, paired.sens AS associated_direction, paired.heure_depart AS associated_time,
              paired.date_locale AS associated_date, paired.statut AS associated_status,
              EXISTS(SELECT 1 FROM reservation r WHERE r.trajet_id = t.id AND r.passager_id = ? AND r.statut = 'active') AS booked,
              EXISTS(SELECT 1 FROM reservation r WHERE r.trajet_id = t.id AND r.passager_id = ? AND r.statut = 'invitee') AS invited";
            $join =
                ' LEFT JOIN trajet paired ON paired.groupe_aller_retour = t.groupe_aller_retour AND paired.id <> t.id';
        }
        return $this->database->fetchAllAssociative(
            "SELECT $columns,
              CONCAT(u.prenom, ' ', u.nom) AS driver, (u.avatar IS NOT NULL) AS has_avatar,
              t.capacite - (SELECT COUNT(*) FROM reservation r WHERE r.trajet_id = t.id AND r.statut IN ('active', 'invitee')) AS available
             FROM trajet t JOIN utilisateur u ON u.id = t.conducteur_id
             $join
             WHERE t.date_locale BETWEEN ? AND ? AND t.statut = 'ouvert' AND u.email_verifie_le IS NOT NULL
               AND u.approuve_le IS NOT NULL AND u.suspendu_le IS NULL AND u.anonymise_le IS NULL
             ORDER BY t.date_locale, t.sens, t.heure_depart, t.id",
            $viewer === null ? [$start, $end] : [$viewer, $viewer, $start, $end],
        );
    }

    public function week(string $start, string $end, int $viewer, DateTimeImmutable $now): array
    {
        $rows = $this->publicOffers($start, $end);
        $members = array_unique([$viewer, ...array_column($rows, 'conducteur_id')]);
        $presence = $rows ? $this->presence->periodPresence($start, $end, $viewer, $members) : [];
        $offers = [];
        foreach ($rows as $row) {
            $date = $row['date_locale'];
            if ($row['pending_count'] && !$this->rules->isUpcoming($date, $row['heure_depart'], $now)) {
                $row['available'] += $row['pending_count'];
            }
            unset($row['pending_count']);
            $row['conflict'] = $this->conflict($row, $presence[$date][$viewer] ?? null, $now);
            $row['score'] = self::offerScore($row, $presence[$date] ?? []);
            $offers[$date][] = $row;
        }

        return ['offers' => $offers, 'engaged' => $this->rules->periodEngagements($viewer, $start, $end, null, $now)];
    }

    private function conflict(array $ride, ?array $own, DateTimeImmutable $now): bool
    {
        $departure = RideRules::departure($ride['date_locale'], $ride['heure_depart']);
        if (!$own || !$departure || $departure <= $now) {
            return false;
        }
        return $ride['sens'] === 'aller'
            ? $departure->add(new DateInterval('PT' . self::ESTIMATED_TRAVEL_MINUTES . 'M')) > $own['first_start']
            : $departure < $own['last_end'];
    }

    private static function offerScore(array $offer, array $presence): ?int
    {
        $key = $offer['sens'] === 'aller' ? 'morning_score' : 'evening_score';
        // Sans horaires comparables, le score reste absent. Un zéro indique un écart mesuré.
        return $presence[$offer['conducteur_id']]['comparison'][$key] ?? null;
    }

    /** @return list<array<string, mixed>> Propositions triées par compatibilité pour le sens concerné. */
    public function offers(
        string $date,
        int $viewer,
        ?array $presence = null,
        ?DateTimeImmutable $now = null,
        ?array $engagedDirections = null,
    ): array {
        $offers = $this->publicOffers($date, $date, $viewer);
        $presence ??= $this->presence->presence($date, $viewer);
        $now ??= $this->rules->now();
        $engaged = array_flip($engagedDirections ?? $this->rules->engagedDirections($viewer, $date, now: $now));
        foreach ($offers as &$offer) {
            $driver = (int) $offer['conducteur_id'];
            $offer['comparison'] = $presence[$driver]['comparison'] ?? null;
            $offer['score'] = self::offerScore($offer, $presence) ?? -1;
            $offer['upcoming'] = $this->rules->isUpcoming($offer['date_locale'], $offer['heure_depart'], $now);
            $offer['conflict'] = $this->conflict($offer, $presence[$viewer] ?? null, $now);
            $offer['direction_engaged'] = isset($engaged[$offer['sens']]);
            $offer['can_join'] = $offer['upcoming'] && $offer['available'] > 0 && !$offer['direction_engaged'];
            $offer['recommended'] = false;
        }
        unset($offer);
        usort(
            $offers,
            static fn(array $a, array $b): int => $b['score'] <=> $a['score'] ?:
            strcmp($a['heure_depart'], $b['heure_depart']) ?:
            $a['id'] <=> $b['id'],
        );
        $recommended = [];
        foreach ($offers as &$offer) {
            if (
                $offer['can_join'] &&
                !$offer['conflict'] &&
                $offer['score'] > 0 &&
                !isset($recommended[$offer['sens']])
            ) {
                $offer['recommended'] = true;
                $recommended[$offer['sens']] = true;
            }
        }
        unset($offer);

        return $this->withPassengers($offers, $viewer, $now);
    }

    public function personalPage(int $userId, string $cutoff, mixed $page): array
    {
        $now = $this->rules->now();
        $instant = $now->format('Y-m-d H:i:s');
        $cutoff = $cutoff ?: '1000-01-01 00:00:00';
        $membership = "
             LEFT JOIN reservation r ON r.trajet_id = t.id AND r.passager_id = ?
             WHERE (t.conducteur_id = ? OR (r.passager_id IS NOT NULL AND r.statut <> 'refusee'))";
        $select = "SELECT t.*, paired.id AS associated_id, paired.sens AS associated_direction, paired.heure_depart AS associated_time,
              paired.date_locale AS associated_date, paired.statut AS associated_status,
              CONCAT(u.prenom, ' ', u.nom) AS driver, (u.avatar IS NOT NULL) AS has_avatar,
              r.statut AS reservation_status,
              t.capacite - (SELECT COUNT(*) FROM reservation q WHERE q.trajet_id = t.id AND q.statut IN ('active', 'invitee')) AS available
             FROM trajet t JOIN utilisateur u ON u.id = t.conducteur_id
             LEFT JOIN trajet paired ON paired.groupe_aller_retour = t.groupe_aller_retour AND paired.id <> t.id
             $membership";
        $order = ' ORDER BY t.date_locale DESC, t.heure_depart, t.id';
        $departure = 'TIMESTAMP(t.date_locale, t.heure_depart)';
        $current = "(t.statut = 'ouvert' AND (t.conducteur_id = ? OR COALESCE(r.statut, '') IN ('active', 'invitee')) AND $departure > ?)";
        // Au premier passage dans l'heure doublée, les départs de cette heure désignent le second passage.
        $boundary = $this->rules->isUpcoming($now->format('Y-m-d'), $now->format('H:i:s'), $now)
            ? $now->setTime((int) $now->format('H') - 1, 59, 59)->format('Y-m-d H:i:s')
            : $instant;
        $parameters = [$userId, $userId, $userId, $boundary];
        $upcoming = $this->database->fetchAllAssociative("$select AND $current $order", $parameters);
        $visible = "COALESCE(r.statut, '') <> 'invitee' AND $departure > ?";
        $listing = HistoryPage::fetch(
            $this->database,
            "$select AND NOT $current AND $visible $order",
            [...$parameters, $cutoff],
            $page,
        );
        $canCleanHistory = (bool) $this->database->fetchOne(
            "SELECT 1 FROM trajet t $membership AND NOT $current AND $visible AND $departure <= ? LIMIT 1",
            [...$parameters, $cutoff, $instant],
        );
        $rides = $this->withPassengers([...$upcoming, ...$listing['rows']], $userId, $now);
        $history = array_splice($rides, count($upcoming));
        $active = $invitations = [];
        foreach ($rides as $ride) {
            if ($ride['reservation_status'] === 'invitee') {
                $invitations[] = $ride;
            } else {
                $active[] = $ride;
            }
        }
        unset($listing['rows']);

        return compact('active', 'invitations', 'history', 'canCleanHistory', 'listing');
    }

    /** @param list<array<string, mixed>> $rides
     * @return list<array<string, mixed>> */
    private function withPassengers(array $rides, int $viewer, ?DateTimeImmutable $now = null): array
    {
        if (!$rides) {
            return [];
        }
        $passengers = $this->database
            ->executeQuery(
                "SELECT r.trajet_id, r.statut, u.id, CONCAT(u.prenom, ' ', u.nom) AS name, (u.avatar IS NOT NULL) AS has_avatar
             FROM reservation r JOIN utilisateur u ON u.id = r.passager_id
             WHERE r.statut IN ('active', 'invitee', 'refusee') AND r.trajet_id IN (?) ORDER BY u.nom, u.prenom, u.id",
                [array_map('intval', array_column($rides, 'id'))],
                [ArrayParameterType::INTEGER],
            )
            ->fetchAllAssociative();
        $byTrip = [];
        foreach ($passengers as $passenger) {
            $byTrip[$passenger['trajet_id']][$passenger['statut']][] = $passenger;
        }
        $duration = new DateInterval('PT' . self::ESTIMATED_TRAVEL_MINUTES . 'M');
        $now ??= $this->rules->now();
        foreach ($rides as &$ride) {
            $ride['passengers'] = $byTrip[$ride['id']]['active'] ?? [];
            $ride['invitees'] = $byTrip[$ride['id']]['invitee'] ?? [];
            $ride['declinedInvitees'] = $byTrip[$ride['id']]['refusee'] ?? [];
            if (
                $ride['invitees'] &&
                !($ride['upcoming'] ?? $this->rules->isUpcoming($ride['date_locale'], $ride['heure_depart'], $now))
            ) {
                $ride['available'] += count($ride['invitees']);
                $ride['invitees'] = [];
            }
            // Les droits de lecture de la note se vérifient par sens, même pour un aller-retour.
            if (
                (int) $ride['conducteur_id'] !== $viewer &&
                !in_array($viewer, array_column($ride['passengers'], 'id'), true) &&
                !($ride['statut'] === 'ouvert' && in_array($viewer, array_column($ride['invitees'], 'id'), true))
            ) {
                $ride['note'] = null;
            }
            $ride['estimated_arrival'] = RideRules::departure($ride['date_locale'], $ride['heure_depart'])
                ?->add($duration)
                ->format(DATE_ATOM);
        }
        unset($ride);

        return $rides;
    }

    private function busyDirections(string $date, DateTimeImmutable $now): array
    {
        $busy = [];
        $rows = $this->database->fetchAllAssociative(
            "SELECT conducteur_id AS user_id, sens, heure_depart, 'active' AS engagement
             FROM trajet WHERE date_locale = ? AND statut = 'ouvert'
             UNION ALL
             SELECT r.passager_id, t.sens, t.heure_depart, r.statut
             FROM reservation r JOIN trajet t ON t.id = r.trajet_id
             WHERE t.date_locale = ? AND t.statut = 'ouvert' AND r.statut IN ('active', 'invitee')",
            [$date, $date],
        );
        foreach ($rows as $row) {
            if ($this->rules->isEngaged($row['engagement'], $date, $row['heure_depart'], $now)) {
                $busy[$row['user_id']][$row['sens']] = true;
            }
        }

        return $busy;
    }

    public function proposalCandidates(
        string $date,
        int $driver,
        array $presence,
        ?DateTimeImmutable $now = null,
    ): array {
        $busy = $this->busyDirections($date, $now ?? $this->rules->now());
        $drivers = [];
        $candidates = [];
        $members = $this->database->fetchAllAssociative(
            "SELECT id, CONCAT(prenom, ' ', nom) AS name, (avatar IS NOT NULL) AS has_avatar
             FROM utilisateur WHERE id <> ? AND email_verifie_le IS NOT NULL AND approuve_le IS NOT NULL
             AND suspendu_le IS NULL AND anonymise_le IS NULL ORDER BY prenom, nom, id",
            [$driver],
        );
        foreach ($members as $member) {
            $comparison = $presence[$member['id']]['comparison'] ?? null;
            $scores = array_diff_key(
                ['aller' => $comparison['morning_score'] ?? null, 'retour' => $comparison['evening_score'] ?? null],
                $busy[$member['id']] ?? [],
            );
            if (count($scores) === 2) {
                $scores['aller_retour'] = $comparison ? (int) round(array_sum($scores) / 2) : null;
            }
            if ($scores !== []) {
                $member['scores'] = $scores;
                $drivers[] = $member;
                if (isset($presence[$member['id']])) {
                    $candidates[] = $member;
                }
            }
        }

        return ['invitationCandidates' => $candidates, 'drivers' => $drivers];
    }
}

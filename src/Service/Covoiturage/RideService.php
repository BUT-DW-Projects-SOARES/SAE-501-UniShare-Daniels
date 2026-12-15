<?php

namespace App\Service\Covoiturage;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\RetryableException;
use App\Service\Notification\NotificationService;

/** Verrouille trajets et utilisateurs pour protéger les places et les engagements par sens. */
final class RideService
{
    public const ESTIMATED_TRAVEL_MINUTES = 35;

    private readonly Connection $database;

    public function __construct(
        private readonly OrmStore $orm,
        private readonly NotificationService $notifications,
        private readonly ?\Closure $clock = null,
    ) {
        $this->database = $orm->connection();
    }

    /** @return array<int, array<string, mixed>> Présences indexées par compte, avec horaires en minutes locales. */
    public function presence(string $date, int $viewer): array
    {
        return $this->periodPresence($date, $date, $viewer)[$date] ?? [];
    }

    private function periodPresence(string $startDate, string $endDate, int $viewer, ?array $members = null): array
    {
        $filter = $members === null ? '' : ' AND u.id IN (?)';
        $rows = $this->database->fetchAllAssociative(
            "SELECT c.date_locale, v.attente_max_aller, v.attente_max_retour, u.id,
                    CONCAT(u.prenom, ' ', u.nom) AS name, (u.avatar IS NOT NULL) AS has_avatar, c.debut_utc, c.fin_utc
             FROM creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id
             JOIN utilisateur u ON u.id = a.utilisateur_id
             JOIN utilisateur v ON v.id = ?
             WHERE c.date_locale BETWEEN ? AND ? AND u.email_verifie_le IS NOT NULL AND u.approuve_le IS NOT NULL
               AND u.suspendu_le IS NULL AND u.anonymise_le IS NULL $filter ORDER BY u.nom, u.prenom, c.debut_utc",
            [$viewer, $startDate, $endDate, ...$members === null ? [] : [$members]],
            $members === null ? [] : [3 => ArrayParameterType::INTEGER],
        );
        $days = [];
        foreach ($rows as $row) {
            $days[$row['date_locale']][] = $row;
        }
        foreach ($days as $date => $courses) {
            $days[$date] = self::dayPresence($date, $viewer, $courses);
        }
        return $days;
    }

    private static function dayPresence(string $date, int $viewer, array $rows): array
    {
        $teachers = [];
        $local = new DateTimeZone('Europe/Paris');
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $teachers[$id] ??= [
                'id' => $id,
                'name' => $row['name'],
                'has_avatar' => $row['has_avatar'],
                'blocks' => [],
            ];
            $from = (new DateTimeImmutable($row['debut_utc'], new DateTimeZone('UTC')))->setTimezone($local);
            $until = (new DateTimeImmutable($row['fin_utc'], new DateTimeZone('UTC')))->setTimezone($local);
            foreach (self::civilSegments($from, $until, $date) as [$start, $end]) {
                $teachers[$id]['blocks'][] = [
                    'start' => sprintf('%02d:%02d', intdiv($start, 60), $start % 60),
                    'end' => sprintf('%02d:%02d', intdiv($end, 60), $end % 60),
                    'start_minute' => $start,
                    'end_minute' => $end,
                ];
                $teachers[$id]['first'] = min($teachers[$id]['first'] ?? $start, $start);
                $teachers[$id]['last'] = max($teachers[$id]['last'] ?? $end, $end);
            }
        }
        $preferences = $rows[0];
        $morningTolerance = (int) ($preferences['attente_max_aller'] ?? CompatibilityScorer::DEFAULT_TOLERANCE);
        $eveningTolerance = (int) ($preferences['attente_max_retour'] ?? CompatibilityScorer::DEFAULT_TOLERANCE);
        $own = $teachers[$viewer] ?? null;
        foreach ($teachers as &$teacher) {
            $teacher['comparison'] = $own
                ? self::compatibility(
                    $own['first'],
                    $own['last'],
                    $teacher['first'],
                    $teacher['last'],
                    $morningTolerance,
                    $eveningTolerance,
                )
                : null;
        }
        unset($teacher);
        uasort(
            $teachers,
            static fn(array $a, array $b): int => ($b['comparison']['morning_score'] ?? -1) +
                ($b['comparison']['evening_score'] ?? -1) <=>
            ($a['comparison']['morning_score'] ?? -1) + ($a['comparison']['evening_score'] ?? -1) ?:
            strcasecmp($a['name'], $b['name']) ?:
            $a['id'] <=> $b['id'],
        );

        return $teachers;
    }

    /** @return list<array{int, int}> */
    private static function civilSegments(DateTimeImmutable $from, DateTimeImmutable $until, string $date): array
    {
        $minute = static fn(DateTimeImmutable $time): int => $time->format('Y-m-d') > $date
            ? 1440
            : (int) $time->format('H') * 60 + (int) $time->format('i');
        $segments = [];
        $start = $minute($from);
        $cursor = $from->getTimestamp();
        $offset = $from->getOffset();
        foreach (
            $from->getTimezone()->getTransitions($from->getTimestamp(), $until->getTimestamp() + 1)
            as $transition
        ) {
            if ($transition['ts'] > $from->getTimestamp() && $transition['offset'] < $offset) {
                // Avant le recul, la borne appartient encore à l'ancien décalage civil.
                $boundary = (new DateTimeImmutable('@' . ($transition['ts'] + $offset)))->setTimezone(
                    new DateTimeZone('UTC'),
                );
                $segments[] = [$start, $minute($boundary)];
                $cursor = $transition['ts'];
                $start = $minute((new DateTimeImmutable('@' . $transition['ts']))->setTimezone($from->getTimezone()));
            }
            $offset = $transition['offset'];
        }
        if ($cursor < $until->getTimestamp()) {
            $segments[] = [$start, $minute($until)];
        }
        sort($segments);
        $merged = [];
        foreach ($segments as [$start, $end]) {
            if ($end < $start) {
                continue;
            }
            $last = count($merged) - 1;
            if ($last >= 0 && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);
            } else {
                $merged[] = [$start, $end];
            }
        }
        return $merged;
    }

    /** @return array{morning_gap: int, evening_gap: int, morning_score: int, evening_score: int} */
    public static function compatibility(
        int $ownFirst,
        int $ownLast,
        int $otherFirst,
        int $otherLast,
        int $morningTolerance = CompatibilityScorer::DEFAULT_TOLERANCE,
        int $eveningTolerance = CompatibilityScorer::DEFAULT_TOLERANCE,
    ): array {
        $morning = abs($ownFirst - $otherFirst);
        $evening = abs($ownLast - $otherLast);

        return [
            'morning_gap' => $morning,
            'evening_gap' => $evening,
            'morning_score' => CompatibilityScorer::score($morning, $morningTolerance),
            'evening_score' => CompatibilityScorer::score($evening, $eveningTolerance),
        ];
    }

    private function publicOffers(string $start, string $end, ?int $viewer = null): array
    {
        $columns = 't.id, t.conducteur_id, t.date_locale, t.sens, t.heure_depart';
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
        $presence = $rows ? $this->periodPresence($start, $end, $viewer, $members) : [];
        $offers = [];
        foreach ($rows as $row) {
            $date = $row['date_locale'];
            $row['score'] = self::offerScore($row, $presence[$date] ?? []);
            $offers[$date][] = $row;
        }

        return ['offers' => $offers, 'engaged' => $this->periodEngagements($viewer, $start, $end, null, $now)];
    }

    private static function offerScore(array $offer, array $presence): ?int
    {
        $key = $offer['sens'] === 'aller' ? 'morning_score' : 'evening_score';
        return $presence[$offer['conducteur_id']]['comparison'][$key] ?? null;
    }

    /** @return list<array<string, mixed>> Propositions triées par compatibilité pour le sens concerné. */
    public function offers(string $date, int $viewer, ?array $presence = null, ?DateTimeImmutable $now = null): array
    {
        $offers = $this->publicOffers($date, $date, $viewer);
        $presence ??= $this->presence($date, $viewer);
        $engaged = array_flip($this->engagedDirections($viewer, $date));
        $now ??= $this->now();
        foreach ($offers as &$offer) {
            $driver = (int) $offer['conducteur_id'];
            $offer['comparison'] = $presence[$driver]['comparison'] ?? null;
            $offer['score'] = self::offerScore($offer, $presence) ?? -1;
            $offer['upcoming'] = $this->isUpcoming($offer['date_locale'], $offer['heure_depart'], $now);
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
            if ($offer['can_join'] && $offer['score'] > 0 && !isset($recommended[$offer['sens']])) {
                $offer['recommended'] = true;
                $recommended[$offer['sens']] = true;
            }
        }
        unset($offer);

        return $this->withPassengers($offers, $viewer, $now);
    }

    /** @return list<array<string, mixed>> */
    public function myRides(int $userId): array
    {
        $rides = $this->database->fetchAllAssociative(
            "SELECT t.*, paired.id AS associated_id, paired.sens AS associated_direction, paired.heure_depart AS associated_time,
              paired.date_locale AS associated_date, paired.statut AS associated_status,
              CONCAT(u.prenom, ' ', u.nom) AS driver, (u.avatar IS NOT NULL) AS has_avatar,
             r.statut AS reservation_status,
             t.capacite - (SELECT COUNT(*) FROM reservation q WHERE q.trajet_id = t.id AND q.statut IN ('active', 'invitee')) AS available
             FROM trajet t JOIN utilisateur u ON u.id = t.conducteur_id
             LEFT JOIN trajet paired ON paired.groupe_aller_retour = t.groupe_aller_retour AND paired.id <> t.id
             LEFT JOIN reservation r ON r.trajet_id = t.id AND r.passager_id = ?
             WHERE t.conducteur_id = ? OR (r.passager_id IS NOT NULL AND r.statut <> 'refusee')
             ORDER BY t.date_locale DESC, t.heure_depart, t.id",
            [$userId, $userId],
        );

        return $this->withPassengers($rides, $userId);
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
        $now ??= $this->now();
        foreach ($rides as &$ride) {
            $ride['passengers'] = $byTrip[$ride['id']]['active'] ?? [];
            $ride['invitees'] = $byTrip[$ride['id']]['invitee'] ?? [];
            $ride['declinedInvitees'] = $byTrip[$ride['id']]['refusee'] ?? [];
            if ($ride['invitees'] && !$this->isUpcoming($ride['date_locale'], $ride['heure_depart'], $now)) {
                $ride['available'] += count($ride['invitees']);
                $ride['invitees'] = [];
            }
            if (
                (int) $ride['conducteur_id'] !== $viewer &&
                !in_array($viewer, array_column($ride['passengers'], 'id'), true) &&
                !($ride['statut'] === 'ouvert' && in_array($viewer, array_column($ride['invitees'], 'id'), true))
            ) {
                $ride['note'] = null;
            }
            $ride['estimated_arrival'] = self::departure($ride['date_locale'], $ride['heure_depart'])
                ?->add($duration)
                ->format(DATE_ATOM);
        }
        unset($ride);

        return $rides;
    }

    private function busyDirections(string $date): array
    {
        $busy = [];
        $now = $this->now();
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
            if ($row['engagement'] !== 'invitee' || $this->isUpcoming($date, $row['heure_depart'], $now)) {
                $busy[$row['user_id']][$row['sens']] = true;
            }
        }

        return $busy;
    }

    public function proposalCandidates(string $date, int $driver, array $presence): array
    {
        $busy = $this->busyDirections($date);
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

    /** @param list<mixed> $invitees
     * @return list<int> */
    private function lockProposalUsers(
        int $driver,
        array $invitees,
        int $capacity,
        string $date,
        array $directions,
        ?int $passenger = null,
    ): array {
        if (count($invitees) + ($passenger === null ? 0 : 1) > $capacity) {
            throw new \DomainException('Prévoyez une place pour chaque personne invitée.');
        }
        $ids = [];
        foreach ($invitees as $invitee) {
            $id = filter_var($invitee, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 2147483647],
            ]);
            if ($id === false || $id === $driver || $id === $passenger || isset($ids[$id])) {
                throw new \DomainException('Vérifiez la liste des personnes invitées.');
            }
            $ids[$id] = $id;
        }
        $users = [$driver, ...array_values($ids)];
        if ($passenger !== null) {
            $users[] = $passenger;
        }
        sort($users, SORT_NUMERIC);
        foreach ($users as $user) {
            $this->lockUser($user);
        }
        foreach ($ids as $id) {
            if (!$this->hasPresence($id, $date) || array_intersect($directions, $this->engagedDirections($id, $date))) {
                throw new \DomainException('Un collègue sélectionné n’est plus disponible. Vérifiez vos invitations.');
            }
        }

        return array_values($ids);
    }

    private function sendInvitations(
        int $inviter,
        array $invitees,
        int $tripId,
        string $date,
        string $direction,
        string $time,
        string $recipient,
        string $note,
    ): void {
        if ($invitees === []) {
            return;
        }
        $actor = $this->orm->one('utilisateur', ['id' => $inviter]);
        $message = sprintf(
            '%s vous invite au trajet %s du %s à %s. Une place vous est gardée jusqu’au départ. Acceptez ou refusez dans Mes trajets.',
            self::messageAuthor($actor, $recipient !== 'all' && $note !== '' ? 48 : 201),
            $direction,
            (new DateTimeImmutable($date))->format('d/m/Y'),
            $time,
        );
        foreach ($invitees as $id) {
            $this->orm->insert('reservation', [
                'trajet_id' => $tripId,
                'passager_id' => $id,
                'statut' => 'invitee',
                'reserve_le' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->notifications->publish(
                $id,
                'trajet_invitation',
                self::withComment($message, (string) $id === $recipient ? $note : ''),
                $inviter,
                sendEmail: true,
                rideId: $tripId,
            );
        }
    }

    public function proposeAsPassenger(
        int $passenger,
        int $driver,
        string $date,
        string $direction,
        string $time,
        string $returnTime,
        int $capacity,
        array $invitees = [],
        string $note = '',
        string $recipient = 'all',
    ): void {
        if ($driver <= 0 || $driver === $passenger) {
            throw new \DomainException('Choisissez un autre membre comme conducteur.');
        }
        if ($capacity < 1 || $capacity > 8) {
            throw new \DomainException('Vérifiez le nombre de places (1 à 8).');
        }
        $note = self::normalizeComment($note);
        $this->transactional(function () use (
            $passenger,
            $driver,
            $date,
            $direction,
            $time,
            $returnTime,
            $capacity,
            $invitees,
            $note,
            $recipient,
        ): void {
            $legs = $direction === 'aller_retour' ? ['aller' => $time, 'retour' => $returnTime] : [$direction => $time];
            $invitees = $this->lockProposalUsers($driver, $invitees, $capacity, $date, array_keys($legs), $passenger);
            self::validateRecipient($recipient, [$driver, ...$invitees]);
            $sharedNote = $recipient === 'all' ? $note : '';
            foreach ($legs as $sense => $departure) {
                $this->requireNoConflict($passenger, $date, (string) $sense);
            }
            $ids =
                $direction === 'aller_retour'
                    ? $this->proposeRoundTrip($driver, $date, $time, $returnTime, $capacity, note: $sharedNote)
                    : [$direction => $this->propose($driver, $date, $direction, $time, $capacity, note: $sharedNote)];
            $actor = $this->orm->one('utilisateur', ['id' => $passenger]);
            foreach ($ids as $sense => $tripId) {
                if ($sharedNote !== '') {
                    $this->orm->update('trajet', ['auteur_note_id' => $passenger], ['id' => $tripId]);
                }
                $this->orm->insert('reservation', [
                    'trajet_id' => $tripId,
                    'passager_id' => $passenger,
                    'statut' => 'active',
                    'reserve_le' => gmdate('Y-m-d H:i:s'),
                ]);
                $this->sendInvitations($passenger, $invitees, $tripId, $date, $sense, $legs[$sense], $recipient, $note);
                $this->notifications->publish(
                    $driver,
                    'trajet_conducteur',
                    self::withComment(
                        sprintf(
                            '%s vous a désigné comme conducteur pour le trajet %s du %s à %s et a réservé une place. Modifiez ou annulez ce trajet dans Mes trajets.',
                            self::messageAuthor($actor, $recipient === (string) $driver && $note !== '' ? 35 : 201),
                            $sense,
                            (new DateTimeImmutable($date))->format('d/m/Y'),
                            $legs[$sense],
                        ),
                        (string) $driver === $recipient ? $note : '',
                    ),
                    $passenger,
                    sendEmail: true,
                    rideId: $tripId,
                );
            }
        });
    }

    public function propose(
        int $userId,
        string $date,
        string $direction,
        string $time,
        int $capacity,
        array $invitees = [],
        string $note = '',
        string $recipient = 'all',
    ): int {
        if (
            !in_array($direction, ['aller', 'retour'], true) ||
            $capacity < 1 ||
            $capacity > 8 ||
            !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)
        ) {
            throw new \DomainException('Vérifiez le sens, l’heure et le nombre de places (1 à 8).');
        }
        $this->ensureFuture($date, $time);
        $note = self::normalizeComment($note);
        return $this->transactional(function (Connection $db) use (
            $userId,
            $date,
            $direction,
            $time,
            $capacity,
            $invitees,
            $note,
            $recipient,
        ): int {
            $invitees = $this->lockProposalUsers($userId, $invitees, $capacity, $date, [$direction]);
            self::validateRecipient($recipient, $invitees);
            $this->ensureFuture($date, $time);
            $this->requireNoConflict($userId, $date, $direction);
            $this->ensureFuture($date, $time);
            $entity = $this->orm->insert('trajet', [
                'conducteur_id' => $userId,
                'date_locale' => $date,
                'sens' => $direction,
                'heure_depart' => $time,
                'capacite' => $capacity,
                'note' => $recipient !== 'all' || $note === '' ? null : $note,
                'auteur_note_id' => $recipient !== 'all' || $note === '' ? null : $userId,
                'statut' => 'ouvert',
            ]);

            $id = (int) $this->orm->row($entity)['id'];
            $this->sendInvitations($userId, $invitees, $id, $date, $direction, $time, $recipient, $note);

            return $id;
        });
    }

    /** @return array{aller: int, retour: int} */
    public function proposeRoundTrip(
        int $userId,
        string $date,
        string $time,
        string $returnTime,
        int $capacity,
        array $invitees = [],
        string $note = '',
        string $recipient = 'all',
    ): array {
        if ($capacity < 1 || $capacity > 8 || strlen($time) !== 5 || strlen($returnTime) !== 5) {
            throw new \DomainException('Vérifiez les heures et le nombre de places (1 à 8).');
        }
        $this->ensureFuture($date, $time);
        $this->ensureFuture($date, $returnTime);
        if ($returnTime <= $time) {
            throw new \DomainException('Le retour doit partir après l’aller.');
        }

        $note = self::normalizeComment($note);
        return $this->transactional(function (Connection $db) use (
            $userId,
            $date,
            $time,
            $returnTime,
            $capacity,
            $invitees,
            $note,
            $recipient,
        ): array {
            $invitees = $this->lockProposalUsers($userId, $invitees, $capacity, $date, ['aller', 'retour']);
            self::validateRecipient($recipient, $invitees);
            $this->ensureFuture($date, $time);
            $this->requireNoConflict($userId, $date, 'aller');
            $this->requireNoConflict($userId, $date, 'retour');
            $this->ensureFuture($date, $time);
            $this->ensureFuture($date, $returnTime);
            $group = bin2hex(random_bytes(16));
            $ids = [];
            foreach (['aller' => $time, 'retour' => $returnTime] as $direction => $departure) {
                $this->ensureFuture($date, $time);
                $this->ensureFuture($date, $returnTime);
                $entity = $this->orm->insert('trajet', [
                    'conducteur_id' => $userId,
                    'date_locale' => $date,
                    'sens' => $direction,
                    'heure_depart' => $departure,
                    'capacite' => $capacity,
                    'note' => $recipient !== 'all' || $note === '' ? null : $note,
                    'auteur_note_id' => $recipient !== 'all' || $note === '' ? null : $userId,
                    'statut' => 'ouvert',
                    'groupe_aller_retour' => $group,
                ]);
                $ids[$direction] = (int) $this->orm->row($entity)['id'];
                $this->sendInvitations(
                    $userId,
                    $invitees,
                    $ids[$direction],
                    $date,
                    $direction,
                    $departure,
                    $recipient,
                    $note,
                );
            }

            return $ids;
        });
    }

    public function joinProposal(
        int $userId,
        int $tripId,
        string $direction,
        string $comment,
        string $recipient = 'all',
        ?array $expectedTrips = null,
    ): bool {
        $directions = match ($direction) {
            'aller', 'retour' => [$direction],
            'aller_retour' => ['aller', 'retour'],
            default => throw new \DomainException('Choisissez l’aller, le retour ou les deux.'),
        };
        $anchor = $this->database->fetchAssociative('SELECT conducteur_id, date_locale FROM trajet WHERE id = ?', [
            $tripId,
        ]);
        if (!$anchor || (int) $anchor['conducteur_id'] === $userId) {
            throw new \DomainException('Ce covoiturage n’est pas disponible.');
        }
        $driver = (int) $anchor['conducteur_id'];
        return $this->transactional(function (Connection $db) use (
            $userId,
            $tripId,
            $directions,
            $expectedTrips,
            $comment,
            $recipient,
            $driver,
            $anchor,
        ): bool {
            $users = [$driver, $userId];
            sort($users, SORT_NUMERIC);
            foreach ($users as $user) {
                $this->lockUser($user);
            }
            $trips = $db->fetchAllAssociative(
                "SELECT id, sens FROM trajet WHERE conducteur_id = ? AND date_locale = ? AND statut = 'ouvert'
                 ORDER BY id FOR UPDATE",
                [$driver, $anchor['date_locale']],
            );
            if (!in_array($tripId, array_map('intval', array_column($trips, 'id')), true)) {
                throw new \DomainException('Ce covoiturage a changé. Rechargez le calendrier.');
            }
            $selected = array_filter(
                $trips,
                static fn(array $trip): bool => in_array($trip['sens'], $directions, true),
            );
            if (
                count($selected) !== count($directions) ||
                count(array_unique(array_column($selected, 'sens'))) !== count($directions)
            ) {
                throw new \DomainException('Le sens sélectionné n’est plus disponible.');
            }
            if ($expectedTrips !== null) {
                foreach ($selected as $trip) {
                    $expected = $expectedTrips[$trip['sens']] ?? null;
                    if (!is_scalar($expected) || (string) $expected !== (string) $trip['id']) {
                        throw new \DomainException('Ce covoiturage a changé. Rechargez le calendrier.');
                    }
                }
            }
            $changed = false;
            foreach ($selected as $trip) {
                $changed =
                    $this->changeReservation($userId, (int) $trip['id'], true, $comment, recipient: $recipient) ||
                    $changed;
            }

            return $changed;
        });
    }

    public function changeReservation(
        int $userId,
        int $tripId,
        bool $join,
        string $comment = '',
        bool $invitation = false,
        string $recipient = 'all',
    ): bool {
        $comment = $join ? self::normalizeComment($comment) : '';
        $driver = $this->database->fetchOne('SELECT conducteur_id FROM trajet WHERE id = ?', [$tripId]);
        if ($driver === false) {
            throw new \DomainException('Ce trajet est introuvable.');
        }
        $driver = (int) $driver;
        if ($driver === $userId) {
            throw new \DomainException('Vous conduisez ce trajet.');
        }
        $confirmed = $comment === '' ? [$driver] : $this->confirmedParticipants($tripId, $driver);
        $participants = array_unique([...$confirmed, $userId]);
        sort($participants);
        return $this->transactional(function (Connection $db) use (
            $userId,
            $tripId,
            $join,
            $driver,
            $participants,
            $confirmed,
            $comment,
            $invitation,
            $recipient,
        ): bool {
            foreach ($participants as $participant) {
                if ($participant !== $driver) {
                    $this->lockUser($participant);
                } else {
                    $db->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$driver]);
                }
            }
            $trip = $this->lockTrip($tripId);
            $this->ensureFuture($trip['date_locale'], $trip['heure_depart']);
            if ((int) $trip['conducteur_id'] !== $driver) {
                throw new \DomainException('Le conducteur a changé. Rechargez le trajet.');
            }
            if ($trip['statut'] !== 'ouvert') {
                throw new \DomainException('Ce trajet a été annulé.');
            }
            if ($comment !== '' && $confirmed !== $this->confirmedParticipants($tripId, $driver, true)) {
                throw new \DomainException('Les participants ont changé. Rechargez le trajet.');
            }
            if ($comment !== '') {
                self::validateRecipient($recipient, array_diff($confirmed, [$userId]));
            }
            $reservation = $db->fetchAssociative(
                'SELECT id, statut FROM reservation WHERE trajet_id = ? AND passager_id = ? FOR UPDATE',
                [$tripId, $userId],
            );
            $pending = ($reservation['statut'] ?? null) === 'invitee';
            if ($invitation && !$pending) {
                return false;
            }
            if (!$invitation && $pending) {
                throw new \DomainException('Répondez à votre invitation depuis Mes trajets.');
            }
            if (!$invitation && ($reservation && $reservation['statut'] === 'active') === $join) {
                return false;
            }
            if ($join) {
                if (
                    !$db->fetchOne(
                        'SELECT id FROM utilisateur WHERE id = ? AND email_verifie_le IS NOT NULL
                     AND approuve_le IS NOT NULL AND suspendu_le IS NULL AND anonymise_le IS NULL',
                        [$trip['conducteur_id']],
                    )
                ) {
                    throw new \DomainException('Le compte du conducteur n’est plus actif.');
                }
                if (!$invitation) {
                    $this->requireNoConflict($userId, $trip['date_locale'], $trip['sens']);
                    $count = (int) $db->fetchOne(
                        "SELECT COUNT(*) FROM reservation WHERE trajet_id = ? AND statut IN ('active', 'invitee')",
                        [$tripId],
                    );
                    if ($count >= (int) $trip['capacite']) {
                        throw new \DomainException('Toutes les places sont réservées.');
                    }
                }
                $this->orm->save(
                    'reservation',
                    ['trajet_id' => $tripId, 'passager_id' => $userId],
                    ['statut' => 'active', 'reserve_le' => gmdate('Y-m-d H:i:s'), 'annule_le' => null],
                );
            } else {
                $this->orm->update(
                    'reservation',
                    ['statut' => $invitation ? 'refusee' : 'annulee', 'annule_le' => gmdate('Y-m-d H:i:s')],
                    ['id' => $reservation['id']],
                );
            }
            $actor = $this->orm->one('utilisateur', ['id' => $userId]);
            $name = self::messageAuthor($actor);
            if ($invitation) {
                $message = sprintf(
                    '%s a %s l’invitation pour le trajet %s du %s à %s.',
                    $name,
                    $join ? 'accepté' : 'refusé',
                    $trip['sens'],
                    (new DateTimeImmutable($trip['date_locale']))->format('d/m/Y'),
                    substr($trip['heure_depart'], 0, 5),
                );
                $type = $join ? 'trajet_invitation_acceptee' : 'trajet_invitation_refusee';
            } else {
                $message = sprintf(
                    '%s %s le trajet %s du %s à %s.',
                    $name,
                    $join ? 'a rejoint' : 'a quitté',
                    $trip['sens'],
                    $trip['date_locale'],
                    substr($trip['heure_depart'], 0, 5),
                );
                $type = $join ? 'reservation' : 'reservation_annulee';
            }
            foreach (array_diff($confirmed, [$userId]) as $target) {
                $includeComment = $recipient === 'all' || (string) $target === $recipient;
                if (!$includeComment && $target !== $driver) {
                    continue;
                }
                $this->notifications->publish(
                    $target,
                    $type,
                    self::withComment($message, $includeComment ? $comment : ''),
                    $userId,
                    sendEmail: true,
                    rideId: $tripId,
                );
            }
            if ($invitation) {
                return true;
            }
            $this->notifications->publish(
                $userId,
                $join ? 'reservation' : 'reservation_annulee',
                $message,
                $userId,
                sendEmail: true,
                sitePrefix: $join ? 'Votre place est réservée. ' : 'Votre réservation a été annulée. ',
                rideId: $tripId,
            );

            return true;
        });
    }

    private function confirmedParticipants(int $tripId, int $driver, bool $lock = false): array
    {
        $passengers = $this->database->fetchFirstColumn(
            "SELECT passager_id FROM reservation WHERE trajet_id = ? AND statut = 'active' ORDER BY passager_id" .
                ($lock ? ' FOR UPDATE' : ''),
            [$tripId],
        );

        return array_unique([$driver, ...array_map('intval', $passengers)]);
    }

    private static function validateRecipient(string $recipient, array $allowed): void
    {
        if ($recipient !== 'all' && !in_array($recipient, array_map('strval', $allowed), true)) {
            throw new \DomainException('Choisissez un destinataire disponible pour chaque sens sélectionné.');
        }
    }

    private static function messageAuthor(array $actor, int $limit = 100): string
    {
        $name = $actor['prenom'] . ' ' . $actor['nom'];
        return mb_strlen($name) > $limit ? mb_substr($name, 0, $limit - 3) . '...' : $name;
    }

    private static function withComment(string $message, string $comment): string
    {
        return $comment === '' ? $message : $message . ' Commentaire : ' . $comment;
    }

    public function contact(int $userId, int $tripId, string $comment, string $recipient = 'all'): void
    {
        $comment = self::normalizeComment($comment);
        if ($comment === '') {
            throw new \DomainException('Saisissez un message.');
        }
        $driver = (int) $this->database->fetchOne('SELECT conducteur_id FROM trajet WHERE id = ?', [$tripId]);
        if (!$driver) {
            throw new \DomainException('Trajet introuvable.');
        }

        $this->transactional(function (Connection $db) use ($userId, $tripId, $driver, $recipient, $comment): void {
            $confirmed = $this->confirmedParticipants($tripId, $driver);
            if (!in_array($userId, $confirmed, true)) {
                throw new \DomainException('Vous ne participez pas à ce trajet.');
            }
            $targets = array_filter(
                $confirmed,
                static fn(int $id): bool => $id !== $userId && ($recipient === 'all' || (string) $id === $recipient),
            );
            if (!$targets) {
                throw new \DomainException('Choisissez un destinataire confirmé pour ce trajet.');
            }
            $participants = [$userId, ...$targets];
            sort($participants, SORT_NUMERIC);
            foreach ($participants as $participant) {
                $this->lockUser($participant);
            }
            $trip = $this->lockTrip($tripId);
            if (
                (int) $trip['conducteur_id'] !== $driver ||
                $trip['statut'] !== 'ouvert' ||
                $confirmed !== $this->confirmedParticipants($tripId, $driver, true) ||
                !$this->isUpcoming($trip['date_locale'], $trip['heure_depart'])
            ) {
                throw new \DomainException('Le trajet ou ses réservations ont changé. Vérifiez vos trajets.');
            }

            $actor = $this->orm->one('utilisateur', ['id' => $userId]);
            $message = sprintf(
                '%s vous écrit au sujet du trajet %s du %s à %s :',
                self::messageAuthor($actor),
                $trip['sens'],
                $trip['date_locale'],
                substr($trip['heure_depart'], 0, 5),
            );
            foreach ($targets as $target) {
                $this->notifications->publish(
                    $target,
                    'trajet_message',
                    $message . ' ' . $comment,
                    $userId,
                    sendEmail: true,
                    rideId: $tripId,
                );
            }
        });
    }

    private static function normalizeComment(string $comment): string
    {
        $comment = trim($comment);
        if (mb_strlen($comment) > 300 || preg_match('//u', $comment) !== 1) {
            throw new \DomainException('Le commentaire est limité à 300 caractères.');
        }
        return trim(preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $comment) ?? '');
    }

    public function edit(
        int $id,
        string $date,
        string $direction,
        string $time,
        int $capacity,
        ?int $driverId = null,
    ): bool {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (
            !$parsed ||
            $parsed->format('Y-m-d') !== $date ||
            !in_array($direction, ['aller', 'retour'], true) ||
            preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time) !== 1 ||
            $capacity < 1 ||
            $capacity > 8
        ) {
            throw new \DomainException('Vérifiez la date, le sens, l’heure et le nombre de places (1 à 8).');
        }
        $departure = self::departure($date, $time);
        if ($departure === null) {
            throw new \DomainException('La date et l’heure de départ sont invalides.');
        }
        $snapshot = $this->orm->one('trajet', ['id' => $id]);
        if (!$snapshot) {
            throw new \DomainException('Ce trajet est introuvable.');
        }
        if ($driverId !== null && (int) $snapshot['conducteur_id'] !== $driverId) {
            throw new \DomainException('Seul le conducteur peut modifier ce trajet.');
        }
        $participantIds = self::participantIds($this->database, $id, (int) $snapshot['conducteur_id']);
        return $this->transactional(function (Connection $db) use (
            $id,
            $date,
            $direction,
            $time,
            $capacity,
            $participantIds,
            $departure,
            $snapshot,
            $driverId,
        ): bool {
            foreach ($participantIds as $userId) {
                if ($userId === $driverId) {
                    $this->lockUser($userId);
                } else {
                    $db->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$userId]);
                }
            }
            $linked = $db->fetchAllAssociative(
                'SELECT * FROM trajet WHERE id = ? OR groupe_aller_retour = ? ORDER BY id FOR UPDATE',
                [$id, $snapshot['groupe_aller_retour']],
            );
            $trip = null;
            foreach ($linked as $candidate) {
                if ((int) $candidate['id'] === $id) {
                    $trip = $candidate;
                }
            }
            if (!$trip || $trip['statut'] !== 'ouvert') {
                throw new \DomainException('Seul un trajet ouvert peut être modifié.');
            }
            if ($driverId !== null) {
                if ((int) $trip['conducteur_id'] !== $driverId) {
                    throw new \DomainException('Seul le conducteur peut modifier ce trajet.');
                }
                $this->ensureFuture($trip['date_locale'], $trip['heure_depart']);
            }
            foreach ($linked as $partner) {
                if ((int) $partner['id'] === $id) {
                    continue;
                }
                if (
                    $date !== $partner['date_locale'] ||
                    $direction === $partner['sens'] ||
                    ($direction === 'aller'
                        ? $time >= substr($partner['heure_depart'], 0, 5)
                        : $time <= substr($partner['heure_depart'], 0, 5))
                ) {
                    throw new \DomainException(
                        'Les trajets liés doivent garder la même date, des sens opposés et un retour après l’aller.',
                    );
                }
            }
            if ($departure <= $this->now()) {
                throw new \DomainException('Choisissez un départ à venir.');
            }
            $reservations = $db->fetchAllAssociative(
                "SELECT passager_id, statut FROM reservation WHERE trajet_id = ? AND statut IN ('active', 'invitee')
                 ORDER BY passager_id FOR UPDATE",
                [$id],
            );
            $recipients = [
                (int) $trip['conducteur_id'],
                ...array_map('intval', array_column($reservations, 'passager_id')),
            ];
            $recipients = array_values(array_unique($recipients));
            sort($recipients, SORT_NUMERIC);
            if ($recipients !== $participantIds) {
                throw new \DomainException('Les participants ont changé. Rechargez le trajet avant de le modifier.');
            }
            if (!$this->isUpcoming($trip['date_locale'], $trip['heure_depart'])) {
                $this->orm->update(
                    'reservation',
                    ['statut' => 'annulee', 'annule_le' => gmdate('Y-m-d H:i:s')],
                    ['trajet_id' => $id, 'statut' => 'invitee'],
                );
                $reservations = array_filter($reservations, static fn(array $row): bool => $row['statut'] === 'active');
                $recipients = [
                    (int) $trip['conducteur_id'],
                    ...array_map('intval', array_column($reservations, 'passager_id')),
                ];
            }
            if (count($reservations) > $capacity) {
                throw new \DomainException('La capacité doit couvrir les places déjà réservées.');
            }
            foreach ($recipients as $userId) {
                if (in_array($direction, $this->engagedDirections($userId, $date, $id), true)) {
                    throw new \DomainException('Un participant a déjà un covoiturage pour cette date et ce sens.');
                }
            }
            if ($departure <= $this->now()) {
                throw new \DomainException('Choisissez un départ à venir.');
            }
            if (
                $date === $trip['date_locale'] &&
                $direction === $trip['sens'] &&
                $time === substr($trip['heure_depart'], 0, 5) &&
                $capacity === (int) $trip['capacite']
            ) {
                return false;
            }
            $this->orm->update(
                'trajet',
                ['date_locale' => $date, 'sens' => $direction, 'heure_depart' => $time, 'capacite' => $capacity],
                ['id' => $id],
            );
            $message = sprintf(
                'Le trajet %s du %s à %s (%d places) a été modifié par %s : trajet %s du %s à %s (%d places).',
                $trip['sens'],
                (new \DateTimeImmutable($trip['date_locale']))->format('d/m/Y'),
                substr($trip['heure_depart'], 0, 5),
                $trip['capacite'],
                $driverId === null ? 'l’administration' : 'le conducteur',
                $direction,
                (new \DateTimeImmutable($date))->format('d/m/Y'),
                $time,
                $capacity,
            );
            foreach ($recipients as $userId) {
                $this->notifications->publish(
                    $userId,
                    'trajet_modifie',
                    $message,
                    $driverId,
                    sendEmail: true,
                    rideId: $id,
                );
            }
            return true;
        });
    }

    public function cancel(int $userId, int $tripId): bool
    {
        $driver = $this->database->fetchOne('SELECT conducteur_id FROM trajet WHERE id = ?', [$tripId]);
        if ($driver === false) {
            throw new \DomainException('Ce trajet est introuvable.');
        }
        if ((int) $driver !== $userId) {
            throw new \DomainException('Seul le conducteur peut annuler ce trajet.');
        }
        $participants = self::participantIds($this->database, $tripId, $userId);
        return $this->transactional(function (Connection $db) use ($userId, $tripId, $participants): bool {
            foreach ($participants as $participant) {
                if ($participant === $userId) {
                    $this->lockUser($userId);
                } else {
                    $db->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$participant]);
                }
            }
            $trip = $this->lockTrip($tripId);
            if ((int) $trip['conducteur_id'] !== $userId) {
                throw new \DomainException('Seul le conducteur peut annuler ce trajet.');
            }
            if ($trip['statut'] === 'annule') {
                return false;
            }
            $this->ensureFuture($trip['date_locale'], $trip['heure_depart']);
            $recipients = self::participantIds($db, $tripId, $userId, true);
            if ($recipients !== $participants) {
                throw new \DomainException('Les participants ont changé. Rechargez le trajet avant de l’annuler.');
            }
            $this->orm->update('trajet', ['statut' => 'annule'], ['id' => $tripId]);
            foreach (['active', 'invitee'] as $status) {
                $this->orm->update(
                    'reservation',
                    ['statut' => 'annulee', 'annule_le' => gmdate('Y-m-d H:i:s')],
                    ['trajet_id' => $tripId, 'statut' => $status],
                );
            }
            $actor = $this->orm->one('utilisateur', ['id' => $userId]);
            $message = sprintf(
                '%s %s a annulé le trajet %s du %s à %s.',
                $actor['prenom'],
                $actor['nom'],
                $trip['sens'],
                $trip['date_locale'],
                substr($trip['heure_depart'], 0, 5),
            );
            foreach ($recipients as $recipient) {
                $this->notifications->publish(
                    $recipient,
                    'trajet_annule',
                    $message,
                    $userId,
                    sendEmail: true,
                    rideId: $tripId,
                );
            }

            return true;
        });
    }

    /** @return list<int> */
    public static function participantIds(Connection $db, int $id, int $driver, bool $lock = false): array
    {
        $passengers = $db->fetchFirstColumn(
            "SELECT passager_id FROM reservation WHERE trajet_id = ? AND statut IN ('active', 'invitee')" .
                ($lock ? ' FOR UPDATE' : ''),
            [$id],
        );
        $ids = array_values(array_unique([$driver, ...array_map('intval', $passengers)]));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /** @param callable(Connection): mixed $operation */
    private function transactional(callable $operation): mixed
    {
        // Seule une transaction externe complète peut être rejouée après un interblocage.
        $nested = $this->database->isTransactionActive();
        for ($attempt = 1; ; ++$attempt) {
            try {
                return $this->orm->transactional($operation);
            } catch (RetryableException $error) {
                if ($nested || $attempt >= 3) {
                    throw $error;
                }
            }
        }
    }

    private function lockUser(int $id): void
    {
        if (
            !$this->database->fetchOne(
                'SELECT id FROM utilisateur WHERE id = ? AND email_verifie_le IS NOT NULL AND approuve_le IS NOT NULL AND suspendu_le IS NULL AND anonymise_le IS NULL FOR UPDATE',
                [$id],
            )
        ) {
            throw new \DomainException('Votre compte doit être actif.');
        }
    }

    private function lockTrip(int $id): array
    {
        $trip = $this->database->fetchAssociative('SELECT * FROM trajet WHERE id = ? FOR UPDATE', [$id]);
        if (!$trip) {
            throw new \DomainException('Ce trajet est introuvable.');
        }

        return $trip;
    }

    private function hasPresence(int $userId, string $date): bool
    {
        return (bool) $this->database->fetchOne(
            'SELECT c.id FROM creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id WHERE a.utilisateur_id = ? AND c.date_locale = ? LIMIT 1 FOR UPDATE',
            [$userId, $date],
        );
    }

    /** @return list<string> */
    public function engagedDirections(int $userId, string $date, ?int $excludeTrip = null): array
    {
        return array_keys($this->periodEngagements($userId, $date, $date, $excludeTrip, $this->now())[$date] ?? []);
    }

    private function periodEngagements(
        int $userId,
        string $start,
        string $end,
        ?int $excludeTrip,
        DateTimeImmutable $now,
    ): array {
        $rows = $this->database->fetchAllAssociative(
            "SELECT t.date_locale, t.sens, t.heure_depart, IF(t.conducteur_id = ?, 'active', r.statut) AS engagement
             FROM trajet t
             LEFT JOIN reservation r ON r.trajet_id = t.id AND r.passager_id = ? AND r.statut IN ('active', 'invitee')
             WHERE t.date_locale BETWEEN ? AND ? AND t.statut = 'ouvert' AND t.id <> ?
               AND (t.conducteur_id = ? OR r.id IS NOT NULL)",
            [$userId, $userId, $start, $end, $excludeTrip ?? 0, $userId],
        );
        $directions = [];
        foreach ($rows as $row) {
            if (
                $row['engagement'] !== 'invitee' ||
                $this->isUpcoming($row['date_locale'], $row['heure_depart'], $now)
            ) {
                $directions[$row['date_locale']][$row['sens']] = true;
            }
        }

        return $directions;
    }

    private function requireNoConflict(int $userId, string $date, string $direction): void
    {
        if (in_array($direction, $this->engagedDirections($userId, $date), true)) {
            throw new \DomainException('Vous avez déjà un trajet actif dans ce sens pour cette journée.');
        }
    }

    public function now(): DateTimeImmutable
    {
        $paris = new DateTimeZone('Europe/Paris');
        return $this->clock !== null ? ($this->clock)()->setTimezone($paris) : new DateTimeImmutable('now', $paris);
    }

    public static function departure(string $date, string $time): ?DateTimeImmutable
    {
        $local = $date . ' ' . (strlen($time) === 5 ? $time . ':00' : $time);
        $departure = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $local, new DateTimeZone('Europe/Paris'));
        return $departure && $departure->format('Y-m-d H:i:s') === $local ? $departure : null;
    }

    public function isUpcoming(string $date, string $time, ?DateTimeImmutable $now = null): bool
    {
        $departure = self::departure($date, $time);
        return $departure !== null && $departure > ($now ?? $this->now());
    }

    private function ensureFuture(string $date, string $time): void
    {
        if (!$this->isUpcoming($date, $time)) {
            throw new \DomainException('Choisissez une date et une heure de départ à venir.');
        }
    }
}

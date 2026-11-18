<?php

namespace App\Service\Covoiturage;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\RetryableException;
use App\Service\Notification\NotificationService;
use App\Service\Notification\UniShareMailer;

/** Verrouille trajets et utilisateurs pour protéger les places et les engagements par sens. */
final class RideService
{
    private readonly Connection $database;

    public function __construct(
        private readonly OrmStore $orm,
        private readonly NotificationService $notifications,
        private readonly UniShareMailer $mailer,
        private readonly ?\Closure $clock = null,
    ) {
        $this->database = $orm->connection();
    }

    /** @return array<int, array<string, mixed>> Présences indexées par compte, avec horaires en minutes locales. */
    public function presence(string $date, int $viewer): array
    {
        $rows = $this->database->fetchAllAssociative(
            "SELECT u.id, CONCAT(u.prenom, ' ', u.nom) AS name, (u.avatar IS NOT NULL) AS has_avatar, c.debut_utc, c.fin_utc
             FROM creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id
             JOIN utilisateur u ON u.id = a.utilisateur_id
             WHERE c.date_locale = ? AND u.email_verifie_le IS NOT NULL AND u.approuve_le IS NOT NULL
               AND u.suspendu_le IS NULL ORDER BY u.nom, u.prenom, c.debut_utc",
            [$date],
        );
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
        $preferences = $this->database->fetchAssociative(
            'SELECT attente_max_aller, attente_max_retour FROM utilisateur WHERE id = ?',
            [$viewer],
        );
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

    /** @return list<array<string, mixed>> Propositions triées par compatibilité pour le sens concerné. */
    public function offers(string $date, int $viewer, ?array $presence = null, ?DateTimeImmutable $now = null): array
    {
        $offers = $this->database->fetchAllAssociative(
            "SELECT t.*, paired.id AS associated_id, paired.sens AS associated_direction, paired.heure_depart AS associated_time,
              paired.date_locale AS associated_date, paired.statut AS associated_status,
              CONCAT(u.prenom, ' ', u.nom) AS driver, (u.avatar IS NOT NULL) AS has_avatar,
              t.capacite - (SELECT COUNT(*) FROM reservation r WHERE r.trajet_id = t.id AND r.statut = 'active') AS available,
              EXISTS(SELECT 1 FROM reservation r WHERE r.trajet_id = t.id AND r.passager_id = ? AND r.statut = 'active') AS booked
             FROM trajet t JOIN utilisateur u ON u.id = t.conducteur_id
             LEFT JOIN trajet paired ON paired.groupe_aller_retour = t.groupe_aller_retour AND paired.id <> t.id
             WHERE t.date_locale = ? AND t.statut = 'ouvert' AND u.email_verifie_le IS NOT NULL
               AND u.approuve_le IS NOT NULL AND u.suspendu_le IS NULL AND u.anonymise_le IS NULL
             ORDER BY t.sens, t.heure_depart, t.id",
            [$viewer, $date],
        );
        $presence ??= $this->presence($date, $viewer);
        $engaged = array_flip($this->engagedDirections($viewer, $date));
        $now ??= $this->now();
        foreach ($offers as &$offer) {
            $driver = (int) $offer['conducteur_id'];
            $offer['comparison'] = $presence[$driver]['comparison'] ?? null;
            $offer['score'] =
                $offer['comparison'][$offer['sens'] === 'aller' ? 'morning_score' : 'evening_score'] ?? -1;
            $offer['upcoming'] = $this->isUpcoming($offer['date_locale'], $offer['heure_depart'], $now);
            $offer['driver_has_presence'] = isset($presence[$driver]);
            $offer['direction_engaged'] = isset($engaged[$offer['sens']]);
            $offer['can_join'] =
                $offer['upcoming'] &&
                $offer['available'] > 0 &&
                !$offer['direction_engaged'] &&
                $offer['driver_has_presence'] &&
                isset($presence[$viewer]);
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

        return $this->withPassengers($offers);
    }

    /** @return list<array<string, mixed>> */
    public function myRides(int $userId): array
    {
        $rides = $this->database->fetchAllAssociative(
            "SELECT t.*, paired.id AS associated_id, paired.sens AS associated_direction, paired.heure_depart AS associated_time,
              paired.date_locale AS associated_date, paired.statut AS associated_status,
              CONCAT(u.prenom, ' ', u.nom) AS driver, (u.avatar IS NOT NULL) AS has_avatar,
             r.statut AS reservation_status,
             t.capacite - (SELECT COUNT(*) FROM reservation q WHERE q.trajet_id = t.id AND q.statut = 'active') AS available
             FROM trajet t JOIN utilisateur u ON u.id = t.conducteur_id
             LEFT JOIN trajet paired ON paired.groupe_aller_retour = t.groupe_aller_retour AND paired.id <> t.id
             LEFT JOIN reservation r ON r.trajet_id = t.id AND r.passager_id = ?
             WHERE t.conducteur_id = ? OR r.passager_id IS NOT NULL
             ORDER BY t.date_locale DESC, t.heure_depart, t.id",
            [$userId, $userId],
        );

        return $this->withPassengers($rides);
    }

    /** @param list<array<string, mixed>> $rides
     * @return list<array<string, mixed>> */
    private function withPassengers(array $rides): array
    {
        if (!$rides) {
            return [];
        }
        $passengers = $this->database
            ->executeQuery(
                "SELECT r.trajet_id, u.id, CONCAT(u.prenom, ' ', u.nom) AS name, (u.avatar IS NOT NULL) AS has_avatar
             FROM reservation r JOIN utilisateur u ON u.id = r.passager_id
             WHERE r.statut = 'active' AND r.trajet_id IN (?) ORDER BY u.nom, u.prenom, u.id",
                [array_map('intval', array_column($rides, 'id'))],
                [ArrayParameterType::INTEGER],
            )
            ->fetchAllAssociative();
        $byTrip = [];
        foreach ($passengers as $passenger) {
            $byTrip[$passenger['trajet_id']][] = $passenger;
        }
        foreach ($rides as &$ride) {
            $ride['passengers'] = $byTrip[$ride['id']] ?? [];
        }
        unset($ride);

        return $rides;
    }

    public function propose(int $userId, string $date, string $direction, string $time, int $capacity): int
    {
        if (
            !in_array($direction, ['aller', 'retour'], true) ||
            $capacity < 1 ||
            $capacity > 8 ||
            !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)
        ) {
            throw new \DomainException('Vérifiez le sens, l’heure et le nombre de places (1 à 8).');
        }
        $this->ensureFuture($date, $time);
        return $this->transactional(function (Connection $db) use ($userId, $date, $direction, $time, $capacity): int {
            $this->lockUser($userId);
            $this->ensureFuture($date, $time);
            $this->requirePresence($userId, $date);
            $this->requireNoConflict($userId, $date, $direction);
            $this->ensureFuture($date, $time);
            $entity = $this->orm->insert('trajet', [
                'conducteur_id' => $userId,
                'date_locale' => $date,
                'sens' => $direction,
                'heure_depart' => $time,
                'capacite' => $capacity,
                'statut' => 'ouvert',
            ]);

            return (int) $this->orm->row($entity)['id'];
        });
    }

    /** @return array{aller: int, retour: int} */
    public function proposeRoundTrip(int $userId, string $date, string $time, string $returnTime, int $capacity): array
    {
        if ($capacity < 1 || $capacity > 8 || strlen($time) !== 5 || strlen($returnTime) !== 5) {
            throw new \DomainException('Vérifiez les heures et le nombre de places (1 à 8).');
        }
        $this->ensureFuture($date, $time);
        $this->ensureFuture($date, $returnTime);
        if ($returnTime <= $time) {
            throw new \DomainException('Le retour doit partir après l’aller.');
        }

        return $this->transactional(function (Connection $db) use (
            $userId,
            $date,
            $time,
            $returnTime,
            $capacity,
        ): array {
            $this->lockUser($userId);
            $this->ensureFuture($date, $time);
            $this->requirePresence($userId, $date);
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
                    'statut' => 'ouvert',
                    'groupe_aller_retour' => $group,
                ]);
                $ids[$direction] = (int) $this->orm->row($entity)['id'];
            }

            return $ids;
        });
    }

    public function changeReservation(int $userId, int $tripId, bool $join): bool
    {
        $driver = $this->database->fetchOne('SELECT conducteur_id FROM trajet WHERE id = ?', [$tripId]);
        if ($driver === false) {
            throw new \DomainException('Ce trajet est introuvable.');
        }
        $driver = (int) $driver;
        if ($driver === $userId) {
            throw new \DomainException('Vous conduisez ce trajet.');
        }
        $participants = [$driver, $userId];
        sort($participants);
        $result = $this->transactional(function (Connection $db) use (
            $userId,
            $tripId,
            $join,
            $driver,
            $participants,
        ): ?array {
            foreach ($participants as $participant) {
                if ($participant === $userId) {
                    $this->lockUser($userId);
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
            $reservation = $this->orm->one('reservation', ['trajet_id' => $tripId, 'passager_id' => $userId]);
            if (($reservation && $reservation['statut'] === 'active') === $join) {
                return null;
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
                if (!$this->hasPresence((int) $trip['conducteur_id'], $trip['date_locale'])) {
                    throw new \DomainException('Le conducteur n’a plus de créneau ADE à Haguenau à cette date.');
                }
                $this->requirePresence($userId, $trip['date_locale']);
                $this->requireNoConflict($userId, $trip['date_locale'], $trip['sens']);
                $count = (int) $db->fetchOne(
                    "SELECT COUNT(*) FROM reservation WHERE trajet_id = ? AND statut = 'active'",
                    [$tripId],
                );
                if ($count >= (int) $trip['capacite']) {
                    throw new \DomainException('Toutes les places sont réservées.');
                }
                $this->orm->save(
                    'reservation',
                    ['trajet_id' => $tripId, 'passager_id' => $userId],
                    ['statut' => 'active', 'reserve_le' => gmdate('Y-m-d H:i:s'), 'annule_le' => null],
                );
            } else {
                $this->orm->update(
                    'reservation',
                    ['statut' => 'annulee', 'annule_le' => gmdate('Y-m-d H:i:s')],
                    ['id' => $reservation['id']],
                );
            }
            $actor = $this->orm->one('utilisateur', ['id' => $userId]);
            $name = $actor['prenom'] . ' ' . $actor['nom'];
            $message = sprintf(
                '%s %s le trajet %s du %s à %s.',
                $name,
                $join ? 'a rejoint' : 'a quitté',
                $trip['sens'],
                $trip['date_locale'],
                substr($trip['heure_depart'], 0, 5),
            );
            $this->notifications->publish(
                (int) $trip['conducteur_id'],
                $join ? 'reservation' : 'reservation_annulee',
                $message,
                $userId,
            );
            $this->notifications->publish(
                $userId,
                $join ? 'reservation' : 'reservation_annulee',
                $join ? 'Votre place est réservée. ' . $message : 'Votre réservation a été annulée. ' . $message,
                $userId,
            );

            return [[(int) $trip['conducteur_id'], $userId], $message];
        });
        if ($result === null) {
            return false;
        }
        $this->send($result[0], $result[1]);

        return true;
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
        $result = $this->transactional(function (Connection $db) use ($userId, $tripId, $participants): ?array {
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
                return null;
            }
            $this->ensureFuture($trip['date_locale'], $trip['heure_depart']);
            $recipients = self::participantIds($db, $tripId, $userId, true);
            if ($recipients !== $participants) {
                throw new \DomainException('Les participants ont changé. Rechargez le trajet avant de l’annuler.');
            }
            $this->orm->update('trajet', ['statut' => 'annule'], ['id' => $tripId]);
            $this->orm->update(
                'reservation',
                ['statut' => 'annulee', 'annule_le' => gmdate('Y-m-d H:i:s')],
                ['trajet_id' => $tripId, 'statut' => 'active'],
            );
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
                $this->notifications->publish($recipient, 'trajet_annule', $message, $userId);
            }

            return [$recipients, $message];
        });
        if ($result === null) {
            return false;
        }
        $this->send($result[0], $result[1]);

        return true;
    }

    /** @return list<int> */
    public static function participantIds(Connection $db, int $id, int $driver, bool $lock = false): array
    {
        $passengers = $db->fetchFirstColumn(
            "SELECT passager_id FROM reservation WHERE trajet_id = ? AND statut = 'active'" .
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

    private function send(array $recipients, string $message): void
    {
        foreach (array_unique($recipients) as $id) {
            $user = $this->orm->one('utilisateur', ['id' => $id]);
            if (
                $user !== null &&
                $user['notifications_email'] &&
                $user['email_verifie_le'] !== null &&
                $user['suspendu_le'] === null
            ) {
                $this->mailer->send($user['email'], 'Votre covoiturage UniShare', $message);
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

    private function requirePresence(int $userId, string $date): void
    {
        if (!$this->hasPresence($userId, $date)) {
            throw new \DomainException('Un créneau ADE à Haguenau est nécessaire pour cette journée.');
        }
    }

    private function hasPresence(int $userId, string $date): bool
    {
        return (bool) $this->database->fetchOne(
            'SELECT c.id FROM creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id WHERE a.utilisateur_id = ? AND c.date_locale = ? LIMIT 1 FOR UPDATE',
            [$userId, $date],
        );
    }

    /** @return list<string> */
    public function engagedDirections(int $userId, string $date): array
    {
        return $this->database->fetchFirstColumn(
            "SELECT DISTINCT t.sens FROM trajet t
             LEFT JOIN reservation r ON r.trajet_id = t.id AND r.passager_id = ? AND r.statut = 'active'
             WHERE t.date_locale = ? AND t.statut = 'ouvert' AND (t.conducteur_id = ? OR r.id IS NOT NULL)",
            [$userId, $date, $userId],
        );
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

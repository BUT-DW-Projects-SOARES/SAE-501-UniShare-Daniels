<?php

namespace App\Service\Covoiturage;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ArrayParameterType;

final class RidePresence
{
    public function __construct(private readonly Connection $database) {}

    /** @return array<int, array<string, mixed>> Présences indexées par compte, avec horaires en minutes locales. */
    public function presence(string $date, int $viewer): array
    {
        return $this->periodPresence($date, $date, $viewer)[$date] ?? [];
    }

    public function periodPresence(string $startDate, string $endDate, int $viewer, ?array $members = null): array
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
            // Au changement d'heure, les bornes de la frise ne sont pas forcément les instants du cours.
            if ($id === $viewer) {
                $teachers[$id]['first_start'] = min($teachers[$id]['first_start'] ?? $from, $from);
                $teachers[$id]['last_end'] = max($teachers[$id]['last_end'] ?? $until, $until);
            }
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
        // Seuls le premier et le dernier cours déterminent les écarts, même si la journée comporte des pauses.
        $morning = abs($ownFirst - $otherFirst);
        $evening = abs($ownLast - $otherLast);

        return [
            'morning_gap' => $morning,
            'evening_gap' => $evening,
            'morning_score' => CompatibilityScorer::score($morning, $morningTolerance),
            'evening_score' => CompatibilityScorer::score($evening, $eveningTolerance),
        ];
    }

    public function hasPresence(int $userId, string $date): bool
    {
        return (bool) $this->database->fetchOne(
            'SELECT c.id FROM creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id WHERE a.utilisateur_id = ? AND c.date_locale = ? LIMIT 1 FOR UPDATE',
            [$userId, $date],
        );
    }
}

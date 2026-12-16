<?php

namespace App\Service\Covoiturage;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

final class RideRules
{
    public function __construct(private readonly Connection $database, private readonly ?\Closure $clock = null) {}

    /** @return list<string> */
    public function engagedDirections(
        int $userId,
        string $date,
        ?int $excludeTrip = null,
        ?DateTimeImmutable $now = null,
    ): array {
        return array_keys(
            $this->periodEngagements($userId, $date, $date, $excludeTrip, $now ?? $this->now())[$date] ?? [],
        );
    }

    public function periodEngagements(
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
            if ($this->isEngaged($row['engagement'], $row['date_locale'], $row['heure_depart'], $now)) {
                $directions[$row['date_locale']][$row['sens']] = true;
            }
        }

        return $directions;
    }

    public function isEngaged(string $status, string $date, string $time, DateTimeImmutable $now): bool
    {
        // Après le départ, une invitation sans réponse ne bloque plus un autre trajet dans ce sens.
        return $status !== 'invitee' || $this->isUpcoming($date, $time, $now);
    }

    public function requireNoConflict(int $userId, string $date, string $direction): void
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

    public static function parseDate(string $date): ?DateTimeImmutable
    {
        return self::departure($date, '00:00');
    }

    /** Accepte les minutes du formulaire et les secondes des trajets enregistrés. */
    public static function departure(string $date, string $time): ?DateTimeImmutable
    {
        $local = $date . ' ' . (strlen($time) === 5 ? $time . ':00' : $time);
        // PHP lève une ValueError sur un octet nul avant toute vérification du format.
        if (str_contains($local, "\0")) {
            return null;
        }
        $departure = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $local, new DateTimeZone('Europe/Paris'));
        // La comparaison exclut aussi les heures inexistantes normalisées au passage à l'heure d'été.
        return $departure && $departure->format('Y-m-d H:i:s') === $local ? $departure : null;
    }

    public function isUpcoming(string $date, string $time, ?DateTimeImmutable $now = null): bool
    {
        $departure = self::departure($date, $time);
        return $departure !== null && $departure > ($now ?? $this->now());
    }

    public function ensureFuture(string $date, string $time): void
    {
        if (!$this->isUpcoming($date, $time)) {
            throw new \DomainException('Choisissez une date et une heure de départ à venir.');
        }
    }
}

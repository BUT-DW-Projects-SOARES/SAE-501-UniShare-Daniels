<?php

declare(strict_types=1);

namespace App\Service\Covoiturage;

final class CompatibilityScorer
{
    public const DEFAULT_TOLERANCE = 240;
    public const MIN_TOLERANCE = 15;
    public const MAX_TOLERANCE = 240;

    /** L'écart et la tolérance sont en minutes, le score conseille sans limiter les réservations. */
    public static function score(int $gap, int $tolerance = self::DEFAULT_TOLERANCE): int
    {
        self::validateTolerance($tolerance);
        if ($gap < 0) {
            throw new \DomainException('L’écart doit être positif ou nul.');
        }
        $ratio = $gap / $tolerance;
        // Les paliers expriment une fraction de la tolérance pour appliquer la même courbe aux deux sens.
        $points = [[0, 100], [0.125, 95], [0.25, 85], [0.5, 65], [0.75, 35], [1, 0]];
        foreach (array_slice($points, 1) as $index => [$right, $score]) {
            if ($ratio <= $right) {
                [$left, $previous] = $points[$index];
                return (int) round($previous + (($score - $previous) * ($ratio - $left)) / ($right - $left));
            }
        }
        return 0;
    }

    public static function validateTolerance(int $tolerance): void
    {
        if ($tolerance < self::MIN_TOLERANCE || $tolerance > self::MAX_TOLERANCE) {
            throw new \DomainException(
                'Choisissez une attente maximale conseillée entière de 15 à 240 minutes pour chaque sens.',
            );
        }
    }
}

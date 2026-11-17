<?php

namespace App\Tests\Unit\Covoiturage;

use App\Entity\Utilisateur;
use App\Service\Covoiturage\CompatibilityScorer;
use PHPUnit\Framework\TestCase;

final class CompatibilityScorerTest extends TestCase
{
    public function testControlPointsInterpolationAndRounding(): void
    {
        foreach (
            [
                [0, 100],
                [15, 95],
                [30, 85],
                [60, 65],
                [90, 35],
                [120, 0],
                [240, 0],
                [6, 98],
                [21, 91],
                [45, 75],
                [75, 50],
                [105, 18],
            ]
            as [$gap, $score]
        ) {
            self::assertSame($score, CompatibilityScorer::score($gap, 120), 'Gap: ' . $gap);
        }
    }

    public function testAllSupportedTolerancesAreBoundedAndMonotone(): void
    {
        for ($tolerance = 15; $tolerance <= 240; ++$tolerance) {
            $previous = 100;
            for ($gap = 0; $gap <= $tolerance + 1; ++$gap) {
                $score = CompatibilityScorer::score($gap, $tolerance);
                self::assertGreaterThanOrEqual(0, $score);
                self::assertLessThanOrEqual($previous, $score);
                $previous = $score;
            }
            self::assertSame(100, CompatibilityScorer::score(0, $tolerance));
            self::assertSame(0, CompatibilityScorer::score($tolerance, $tolerance));
        }
    }

    public function testInvalidInputsAreRejected(): void
    {
        foreach ([[-1, 120], [0, 0], [0, 14], [0, 241], [0, -1]] as [$gap, $tolerance]) {
            try {
                CompatibilityScorer::score($gap, $tolerance);
                self::fail('Invalid values must be rejected.');
            } catch (\DomainException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }

    public function testEntityDefaultsAndValidation(): void
    {
        $user = new Utilisateur();
        self::assertSame(120, $user->getAttenteMaxAller());
        self::assertSame(120, $user->getAttenteMaxRetour());
        $user->setAttenteMaxAller(15)->setAttenteMaxRetour(240);
        self::assertSame(15, $user->getAttenteMaxAller());
        self::assertSame(240, $user->getAttenteMaxRetour());
        foreach (['setAttenteMaxAller', 'setAttenteMaxRetour'] as $setter) {
            try {
                $user->$setter(241);
                self::fail('Invalid tolerance must be rejected.');
            } catch (\DomainException) {
                self::assertSame(15, $user->getAttenteMaxAller());
                self::assertSame(240, $user->getAttenteMaxRetour());
            }
        }
    }
}

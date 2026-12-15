<?php

namespace App\Tests\Unit\Covoiturage;

use App\Service\Covoiturage\RideService;
use PHPUnit\Framework\TestCase;

final class CompatibilityTest extends TestCase
{
    public function testIdenticalHoursReachTheMaximumInBothDirections(): void
    {
        $result = RideService::compatibility(480, 960, 480, 960);
        self::assertSame(100, $result['morning_score']);
        self::assertSame(100, $result['evening_score']);
        self::assertSame(0, $result['morning_gap']);
        self::assertSame(0, $result['evening_gap']);
    }

    public function testDifferentTolerancesPreserveTheActualGaps(): void
    {
        $result = RideService::compatibility(480, 960, 510, 990, 30, 120);
        self::assertSame(
            ['morning_gap' => 30, 'evening_gap' => 30, 'morning_score' => 0, 'evening_score' => 85],
            $result,
        );
    }

    public function testDirectionsRemainIndependentAndScoresStayBounded(): void
    {
        $result = RideService::compatibility(480, 960, 540, 1140);
        self::assertSame(85, $result['morning_score']);
        self::assertSame(35, $result['evening_score']);
        self::assertSame(60, $result['morning_gap']);
        self::assertSame(180, $result['evening_gap']);
    }
}

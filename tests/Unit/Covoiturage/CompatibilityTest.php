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

    public function testDirectionsRemainIndependentAndScoresStayBounded(): void
    {
        $result = RideService::compatibility(480, 960, 540, 1140);
        self::assertSame(50, $result['morning_score']);
        self::assertSame(0, $result['evening_score']);
        self::assertSame(60, $result['morning_gap']);
        self::assertSame(180, $result['evening_gap']);
    }
}

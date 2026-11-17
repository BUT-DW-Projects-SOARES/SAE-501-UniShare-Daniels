<?php

namespace App\Tests\Unit\Presence;

use App\Service\Presence\IutPresence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IutPresenceTest extends TestCase
{
    public function testCampusAndApplicationBoundary(): void
    {
        IutPresence::validatePosition(48.8164, 7.7868, 100);
        $delta = rad2deg(199 / 6371000);
        IutPresence::validatePosition(48.8164 + $delta, 7.7868, 100);
        $this->expectException(\DomainException::class);
        IutPresence::validatePosition(48.8164 + rad2deg(201 / 6371000), 7.7868, 100);
    }

    #[DataProvider('invalidPositions')]
    public function testInvalidOrUncertainPositionIsRejected(mixed $latitude, mixed $longitude, mixed $accuracy): void
    {
        $this->expectException(\DomainException::class);
        IutPresence::validatePosition($latitude, $longitude, $accuracy);
    }

    public function testRotondeAndItsBoundaryUseTheirOwnCentre(): void
    {
        IutPresence::validatePosition(48.5912264325338, 7.72610093327335, 100, 'rotonde');
        IutPresence::validatePosition(48.5912264325338 + rad2deg(199 / 6371000), 7.72610093327335, 100, 'rotonde');
        self::assertSame('Rotonde P+R', IutPresence::label('rotonde'));
        $this->expectException(\DomainException::class);
        IutPresence::validatePosition(48.5912264325338 + rad2deg(201 / 6371000), 7.72610093327335, 100, 'rotonde');
    }

    #[DataProvider('wrongPlaces')]
    public function testEachLocationRejectsTheOtherCentre(float $latitude, float $longitude, string $lieu): void
    {
        $this->expectException(\DomainException::class);
        IutPresence::validatePosition($latitude, $longitude, 5, $lieu);
    }

    public static function wrongPlaces(): iterable
    {
        yield [48.8164, 7.7868, 'rotonde'];
        yield [48.5912264325338, 7.72610093327335, 'iut'];
    }

    #[DataProvider('invalidPlaces')]
    public function testLocationIsAnExplicitEnum(mixed $lieu): void
    {
        $this->expectException(\DomainException::class);
        IutPresence::validatePosition(48.8164, 7.7868, 5, $lieu);
    }

    public static function invalidPlaces(): iterable
    {
        yield [''];
        yield ['ROTONDE'];
        yield ['elsewhere'];
        yield [null];
        yield [[]];
        yield [true];
        yield [1];
    }

    public static function invalidPositions(): iterable
    {
        yield [NAN, 7.7868, 10];
        yield [48.8164, INF, 10];
        yield [48.8164, 7.7868, INF];
        yield ['1e999', 7.7868, 10];
        yield [null, 7.7868, 10];
        yield [[], 7.7868, 10];
        yield [true, 7.7868, 10];
        yield ['not a number', 7.7868, 10];
        yield [91, 7.7868, 10];
        yield [-91, 7.7868, 10];
        yield [48.8164, 181, 10];
        yield [48.8164, -181, 10];
        yield [48.8164, 7.7868, 0];
        yield [48.8164, 7.7868, -1];
        yield [48.8164, 7.7868, 100.01];
        yield [48.85, 7.7868, 10];
        yield [-90, -180, 10];
        yield [90, 180, 10];
    }
}

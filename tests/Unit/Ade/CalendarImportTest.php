<?php

namespace App\Tests\Unit\Ade;

use App\Service\Ade\CalendarImport;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class CalendarImportTest extends TestCase
{
    public function testHaguenauRoomAliasesExcludeOtherSitesAndMissingLocations(): void
    {
        $calendar = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\n";
        foreach (
            [
                'A1TP06_INFO',
                'B1TD09',
                'B1TD11_6tableaux\\,B1TP03_PROJ',
                'Amphi 1',
                'Amphi Elsa Laugel-Erny (Amphi 2)',
                'Strasbourg',
                'Strasbourg - B1TD09',
                '',
                'Salle inconnue',
                null,
            ]
            as $index => $location
        ) {
            $calendar .=
                "BEGIN:VEVENT\r\nUID:test-" . $index . "\r\nDTSTART:20261119T070000Z\r\nDTEND:20261119T090000Z\r\n";
            if ($location !== null) {
                $calendar .= 'LOCATION:' . $location . "\r\n";
            }
            $calendar .= "END:VEVENT\r\n";
        }
        $calendar .= "END:VCALENDAR\r\n";
        $zone = new DateTimeZone('Europe/Paris');
        $rows = CalendarImport::parse(
            $calendar,
            new DateTimeImmutable('2026-11-19', $zone),
            new DateTimeImmutable('2026-11-20', $zone),
        );
        self::assertCount(5, $rows);
        self::assertCount(5, array_unique(array_column($rows, 'uid_ical')));
        self::assertSame(['2026-11-19'], array_values(array_unique(array_column($rows, 'date_locale'))));
    }

    public function testPresenceKeepsSeparateClassesAtHaguenau(): void
    {
        $calendar = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\n";
        foreach (
            [
                ['matin', '20261119T070000Z', '20261119T090000Z', 'IUT de Haguenau'],
                ['apres-midi', '20261119T130000Z', '20261119T150000Z', 'Haguenau - salle 101'],
                ['autre-site', '20261119T090000Z', '20261119T110000Z', 'Strasbourg'],
            ]
            as [$uid, $start, $end, $location]
        ) {
            $calendar .=
                "BEGIN:VEVENT\r\nUID:" .
                $uid .
                "\r\nDTSTART:" .
                $start .
                "\r\nDTEND:" .
                $end .
                "\r\nLOCATION:" .
                $location .
                "\r\nEND:VEVENT\r\n";
        }
        $calendar .= "END:VCALENDAR\r\n";
        $zone = new DateTimeZone('Europe/Paris');
        $rows = CalendarImport::parse(
            $calendar,
            new DateTimeImmutable('2026-11-19', $zone),
            new DateTimeImmutable('2026-11-20', $zone),
        );

        self::assertCount(2, $rows);
        self::assertSame(['2026-11-19', '2026-11-19'], array_column($rows, 'date_locale'));
        self::assertSame('2026-11-19 07:00:00', $rows[0]['debut_utc']);
        self::assertSame('2026-11-19 13:00:00', $rows[1]['debut_utc']);
        self::assertSame(
            $rows,
            CalendarImport::parse(
                $calendar,
                new DateTimeImmutable('2026-11-19', $zone),
                new DateTimeImmutable('2026-11-20', $zone),
            ),
        );
    }
}

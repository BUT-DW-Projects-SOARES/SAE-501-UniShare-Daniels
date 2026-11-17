<?php

namespace App\Tests\Unit\Ade;

use App\Service\Ade\CalendarImport;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class CalendarImportTest extends TestCase
{
    public function testPresenceKeepsSeparateClassesAndIgnoresOtherSites(): void
    {
        $calendar = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\n";
        foreach ([
            ['matin', '20261119T070000Z', '20261119T090000Z', 'IUT de Haguenau'],
            ['apres-midi', '20261119T130000Z', '20261119T150000Z', 'Haguenau - salle 101'],
            ['autre-site', '20261119T090000Z', '20261119T110000Z', 'Strasbourg'],
        ] as [$uid, $start, $end, $location]) {
            $calendar .= "BEGIN:VEVENT\r\nUID:".$uid."\r\nDTSTART:".$start."\r\nDTEND:".$end."\r\nLOCATION:".$location."\r\nEND:VEVENT\r\n";
        }
        $calendar .= "END:VCALENDAR\r\n";
        $zone = new DateTimeZone('Europe/Paris');
        $rows = CalendarImport::parse($calendar, new DateTimeImmutable('2026-11-19', $zone), new DateTimeImmutable('2026-11-20', $zone));

        self::assertCount(2, $rows);
        self::assertSame(['2026-11-19', '2026-11-19'], array_column($rows, 'date_locale'));
        self::assertSame('2026-11-19 07:00:00', $rows[0]['debut_utc']);
        self::assertSame('2026-11-19 13:00:00', $rows[1]['debut_utc']);
        self::assertSame($rows, CalendarImport::parse($calendar, new DateTimeImmutable('2026-11-19', $zone), new DateTimeImmutable('2026-11-20', $zone)));
    }
}

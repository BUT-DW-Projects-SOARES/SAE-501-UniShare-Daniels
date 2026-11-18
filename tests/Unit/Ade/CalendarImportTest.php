<?php

namespace App\Tests\Unit\Ade;

use App\Service\Ade\CalendarImport;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class CalendarImportTest extends TestCase
{
    public function testTruncatedExportIsDifferentFromACompleteEmptyCalendar(): void
    {
        $start = new DateTimeImmutable('2026-11-01T00:00:00+01:00');
        $end = new DateTimeImmutable('2026-12-01T00:00:00+01:00');
        $header = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\n";
        self::assertSame([], CalendarImport::parse($header . "END:VCALENDAR\r\n", $start, $end));
        self::assertSame([], CalendarImport::parse($header . "END:VCALE\r\n NDAR\r\n", $start, $end));
        self::assertSame([], CalendarImport::parse($header . "EN\n\tD:VCALENDAR\n", $start, $end));
        $this->expectException(\UnexpectedValueException::class);
        CalendarImport::parse($header, $start, $end);
    }

    public function testOverlappingCoursesAreClippedToAHalfOpenWindowWithStableIdentity(): void
    {
        $zone = new DateTimeZone('Europe/Paris');
        foreach ([false, true] as $recurring) {
            foreach ([false, true] as $duration) {
                $calendar =
                    "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\nBEGIN:VEVENT\r\nUID:overlap\r\nLOCATION:Haguenau\r\nDTSTART;TZID=Europe/Paris:20261017T233000\r\n";
                $calendar .= $duration ? "DURATION:PT2H\r\n" : "DTEND;TZID=Europe/Paris:20261018T013000\r\n";
                $calendar .= $recurring ? "RRULE:FREQ=DAILY;COUNT=2\r\n" : '';
                $calendar .= "END:VEVENT\r\nEND:VCALENDAR\r\n";
                $rows = CalendarImport::parse(
                    $calendar,
                    new DateTimeImmutable('2026-10-18', $zone),
                    new DateTimeImmutable('2026-10-19', $zone),
                );
                self::assertCount($recurring ? 2 : 1, $rows);
                self::assertSame('2026-10-18', $rows[0]['date_locale']);
                self::assertSame('2026-10-17 22:00:00', $rows[0]['debut_utc']);
                self::assertSame('2026-10-17 23:30:00', $rows[0]['fin_utc']);
                $wider = CalendarImport::parse(
                    $calendar,
                    new DateTimeImmutable('2026-10-17', $zone),
                    new DateTimeImmutable('2026-10-20', $zone),
                );
                self::assertSame($wider[1]['uid_ical'], $rows[0]['uid_ical']);
                self::assertSame($wider[1]['identifiant_occurrence'], $rows[0]['identifiant_occurrence']);
                foreach ($rows as $row) {
                    self::assertSame('2026-10-18', $row['date_locale']);
                    self::assertLessThan($row['fin_utc'], $row['debut_utc']);
                    self::assertLessThanOrEqual('2026-10-18 22:00:00', $row['fin_utc']);
                }
            }
        }
    }

    public function testWindowBoundsInUtcAndParisProduceTheSameCivilSegments(): void
    {
        $calendar =
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\nBEGIN:VEVENT\r\nUID:timezone-window\r\nLOCATION:Haguenau\r\nDTSTART;TZID=Europe/Paris:20261017T233000\r\nDTEND;TZID=Europe/Paris:20261018T013000\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $paris = new DateTimeZone('Europe/Paris');
        $rows = CalendarImport::parse(
            $calendar,
            new DateTimeImmutable('2026-10-18', $paris),
            new DateTimeImmutable('2026-10-19', $paris),
        );
        self::assertCount(1, $rows);
        self::assertSame('2026-10-18', $rows[0]['date_locale']);
        self::assertSame(
            $rows,
            CalendarImport::parse(
                $calendar,
                new DateTimeImmutable('2026-10-17T22:00:00Z'),
                new DateTimeImmutable('2026-10-18T22:00:00Z'),
            ),
        );
    }

    public function testRecurringCivilDayDurationKeepsOverlapAfterTheSummerClockChange(): void
    {
        $calendar =
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\nBEGIN:VEVENT\r\nUID:summer-overlap\r\nLOCATION:Haguenau\r\nDTSTART;TZID=Europe/Paris:20260329T003000\r\nDURATION:P1D\r\nRRULE:FREQ=DAILY;COUNT=4\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
        $paris = new DateTimeZone('Europe/Paris');
        $rows = CalendarImport::parse(
            $calendar,
            new DateTimeImmutable('2026-03-31', $paris),
            new DateTimeImmutable('2026-04-01', $paris),
        );
        self::assertCount(2, $rows);
        self::assertSame('2026-03-30 22:00:00', $rows[0]['debut_utc']);
        self::assertSame('2026-03-30 22:30:00', $rows[0]['fin_utc']);
        self::assertSame('2026-03-30 22:30:00', $rows[1]['debut_utc']);
        self::assertSame('2026-03-31 22:00:00', $rows[1]['fin_utc']);
        $wider = CalendarImport::parse(
            $calendar,
            new DateTimeImmutable('2026-03-29', $paris),
            new DateTimeImmutable('2026-04-02', $paris),
        );
        $sameDay = array_values(
            array_filter($wider, static fn(array $row): bool => $row['date_locale'] === '2026-03-31'),
        );
        self::assertSame(
            array_column($sameDay, 'identifiant_occurrence'),
            array_column($rows, 'identifiant_occurrence'),
        );
        self::assertSame(['2026-03-31', '2026-03-31'], array_column($rows, 'date_locale'));
    }

    public function testCoursesTouchingWindowBoundsHaveNoZeroDurationSegment(): void
    {
        $zone = new DateTimeZone('Europe/Paris');
        $calendar = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\n";
        foreach (
            [
                ['before', '20261017T220000', '20261018T000000'],
                ['after', '20261019T000000', '20261019T020000'],
                ['spanning', '20261017T230000', '20261019T010000'],
            ]
            as [$uid, $from, $until]
        ) {
            $calendar .= "BEGIN:VEVENT\r\nUID:$uid\r\nLOCATION:Haguenau\r\nDTSTART;TZID=Europe/Paris:$from\r\nDTEND;TZID=Europe/Paris:$until\r\nEND:VEVENT\r\n";
        }
        $calendar .= "END:VCALENDAR\r\n";
        $rows = CalendarImport::parse(
            $calendar,
            new DateTimeImmutable('2026-10-18', $zone),
            new DateTimeImmutable('2026-10-19', $zone),
        );
        self::assertCount(1, $rows);
        self::assertSame(hash('sha256', 'spanning'), $rows[0]['uid_ical']);
        self::assertSame('2026-10-17 22:00:00', $rows[0]['debut_utc']);
        self::assertSame('2026-10-18 22:00:00', $rows[0]['fin_utc']);
        $partial = CalendarImport::parse(
            $calendar,
            new DateTimeImmutable('2026-10-18 10:00', $zone),
            new DateTimeImmutable('2026-10-18 11:00', $zone),
        );
        self::assertCount(1, $partial);
        self::assertSame('2026-10-18 08:00:00', $partial[0]['debut_utc']);
        self::assertSame('2026-10-18 09:00:00', $partial[0]['fin_utc']);
        self::assertSame($rows[0]['identifiant_occurrence'], $partial[0]['identifiant_occurrence']);
    }

    public function testDurationMatchesExplicitEndAcrossCivilDaysAndTimezones(): void
    {
        $zone = new DateTimeZone('Europe/Paris');
        $start = new DateTimeImmutable('2026-10-24', $zone);
        $end = new DateTimeImmutable('2026-10-27', $zone);
        foreach (
            [
                ['DTSTART;TZID=Europe/Paris:20261024T233000', 'PT4H', 'DTEND;TZID=Europe/Paris:20261025T023000'],
                ['DTSTART:20261024T213000Z', 'PT4H', 'DTEND:20261025T013000Z'],
                ['DTSTART:20261024T120000Z', 'P1D', 'DTEND:20261025T120000Z'],
                ['DTSTART;TZID=Europe/Paris:20261024T120000', 'P1D', 'DTEND;TZID=Europe/Paris:20261025T120000'],
            ]
            as [$from, $duration, $until]
        ) {
            $prefix =
                "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\nBEGIN:VEVENT\r\nUID:duration\r\nLOCATION:Haguenau\r\n" .
                $from .
                "\r\n";
            $suffix = "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
            $expected = CalendarImport::parse($prefix . $until . $suffix, $start, $end);
            self::assertNotEmpty($expected);
            self::assertSame(
                $expected,
                CalendarImport::parse($prefix . 'DURATION:' . $duration . $suffix, $start, $end),
            );
            self::assertCount(2, $expected);
        }
    }

    public function testRecurringDurationsKeepTheirOriginalTimezoneAcrossBothClockChanges(): void
    {
        $paris = new DateTimeZone('Europe/Paris');
        $utc = new DateTimeZone('UTC');
        foreach (['2026-10-24', '2026-03-28'] as $date) {
            foreach ([$paris, $utc] as $sourceZone) {
                foreach (['P1D', 'PT4H'] as $duration) {
                    foreach ([false, true] as $excludeMiddle) {
                        $first = new DateTimeImmutable(
                            $date . ($duration === 'P1D' ? ' 12:00' : ' 23:30'),
                            $sourceZone,
                        );
                        $property = $sourceZone === $utc ? ':' : ';TZID=Europe/Paris:';
                        $format = $sourceZone === $utc ? 'Ymd\\THis\\Z' : 'Ymd\\THis';
                        $calendar =
                            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\nBEGIN:VEVENT\r\nUID:recurring-duration\r\nLOCATION:Haguenau\r\nDTSTART" .
                            $property .
                            $first->format($format) .
                            "\r\nRRULE:FREQ=DAILY;COUNT=3\r\nDURATION:" .
                            $duration .
                            "\r\n";
                        if ($excludeMiddle) {
                            $calendar .= 'EXDATE' . $property . $first->modify('+1 day')->format($format) . "\r\n";
                        }
                        $calendar .= "END:VEVENT\r\nEND:VCALENDAR\r\n";
                        $rows = CalendarImport::parse(
                            $calendar,
                            new DateTimeImmutable($date, $paris),
                            (new DateTimeImmutable($date, $paris))->modify('+5 days'),
                        );
                        $expected = [];
                        foreach ($excludeMiddle ? [0, 2] : [0, 1, 2] as $offset) {
                            $from = $first->modify('+' . $offset . ' days')->setTimezone($paris);
                            $until = $first
                                ->modify('+' . $offset . ' days')
                                ->add(new \DateInterval($duration))
                                ->setTimezone($paris);
                            for ($block = $from; $block < $until; $block = $blockEnd) {
                                $blockEnd = min($block->modify('tomorrow')->setTime(0, 0), $until);
                                $expected[] = [
                                    'date_locale' => $block->format('Y-m-d'),
                                    'debut_utc' => $block->setTimezone($utc)->format('Y-m-d H:i:s'),
                                    'fin_utc' => $blockEnd->setTimezone($utc)->format('Y-m-d H:i:s'),
                                ];
                            }
                        }
                        self::assertSame(
                            $expected,
                            array_map(
                                static fn(array $row): array => array_intersect_key(
                                    $row,
                                    array_flip(['date_locale', 'debut_utc', 'fin_utc']),
                                ),
                                $rows,
                            ),
                            $date . ' ' . $sourceZone->getName() . ' ' . $duration,
                        );
                    }
                }
            }
        }
    }

    public function testMissingZeroAndNegativeDurationDoNotCreatePresence(): void
    {
        foreach (['', 'DURATION:PT0S', 'DURATION:-PT1H'] as $duration) {
            $calendar =
                "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\nBEGIN:VEVENT\r\nUID:invalid\r\nLOCATION:Haguenau\r\nDTSTART:20261119T080000Z\r\n" .
                $duration .
                "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
            self::assertSame(
                [],
                CalendarImport::parse(
                    $calendar,
                    new DateTimeImmutable('2026-11-19'),
                    new DateTimeImmutable('2026-11-20'),
                ),
            );
        }
    }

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
                'Campus Strasbourg\\, B1TD09',
                'B1TD09\\, site de Strasbourg',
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

    public function testConfiguredRoomAliasesMatchOnlyExactRoomCodes(): void
    {
        $calendar = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\n";
        foreach (
            ['A2TP99_GEII', 'a2tp99_geii ', 'A2TP99_GEII_ANNEXE', 'Strasbourg - A2TP99_GEII', 'Amphi 8']
            as $index => $location
        ) {
            $calendar .= "BEGIN:VEVENT\r\nUID:extra-$index\r\nDTSTART:20261119T070000Z\r\nDTEND:20261119T090000Z\r\nLOCATION:$location\r\nEND:VEVENT\r\n";
        }
        $calendar .= "END:VCALENDAR\r\n";

        $start = new DateTimeImmutable('2026-11-19T00:00:00+01:00');
        $end = new DateTimeImmutable('2026-11-20T00:00:00+01:00');
        self::assertSame([], CalendarImport::parse($calendar, $start, $end));
        self::assertSame(
            [hash('sha256', 'extra-0'), hash('sha256', 'extra-1')],
            array_column(CalendarImport::parse($calendar, $start, $end, [' A2TP99_GEII ']), 'uid_ical'),
        );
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

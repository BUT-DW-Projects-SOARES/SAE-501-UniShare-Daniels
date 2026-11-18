<?php

namespace App\Tests\Unit\Ade;

use App\Service\Ade\CalendarImport;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\InvalidDataException;

final class CalendarImportTest extends TestCase
{
    public function testExplicitDatesCompleteTheRecurrenceRuleWithoutDuplicatingOrRestoringExceptions(): void
    {
        $calendar = <<<'ICS'
        BEGIN:VCALENDAR
        VERSION:2.0
        PRODID:-//UniShare//FR
        BEGIN:VTIMEZONE
        TZID:UniShare-Haguenau
        X-LIC-LOCATION:Europe/Paris
        BEGIN:STANDARD
        DTSTART:19961027T030000
        TZOFFSETFROM:+0200
        TZOFFSETTO:+0100
        RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU
        END:STANDARD
        BEGIN:DAYLIGHT
        DTSTART:19960331T020000
        TZOFFSETFROM:+0100
        TZOFFSETTO:+0200
        RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU
        END:DAYLIGHT
        END:VTIMEZONE
        BEGIN:VEVENT
        UID:combined
        DTSTAMP:20261001T090000Z
        DTSTART;TZID=UniShare-Haguenau:20261019T090000
        DTEND;TZID=UniShare-Haguenau:20261019T100000
        RRULE:FREQ=WEEKLY;COUNT=5
        RDATE;TZID=UniShare-Haguenau:20261026T090000,20261027T090000,20261028T090000,20261103T090000
        EXDATE;TZID=UniShare-Haguenau:20261027T090000,20261109T090000
        LOCATION:IUT de Haguenau
        END:VEVENT
        BEGIN:VEVENT
        UID:combined
        DTSTAMP:20261001T090000Z
        RECURRENCE-ID;TZID=UniShare-Haguenau:20261103T090000
        DTSTART;TZID=UniShare-Haguenau:20261104T113000
        DTEND;TZID=UniShare-Haguenau:20261104T123000
        LOCATION:IUT de Haguenau
        END:VEVENT
        END:VCALENDAR
        ICS;

        $start = new DateTimeImmutable('2026-10-19T00:00:00+02:00');
        $end = new DateTimeImmutable('2026-11-17T00:00:00+01:00');
        $rows = CalendarImport::parse($calendar, $start, $end);
        $times = array_column($rows, 'debut_utc');
        sort($times);
        self::assertSame(
            [
                '2026-10-19 07:00:00',
                '2026-10-26 08:00:00',
                '2026-10-28 08:00:00',
                '2026-11-02 08:00:00',
                '2026-11-04 10:30:00',
                '2026-11-16 08:00:00',
            ],
            $times,
        );

        $explicitOnly = preg_replace('/^RRULE:FREQ=WEEKLY;COUNT=5\R/m', '', $calendar);
        $times = array_column(CalendarImport::parse($explicitOnly, $start, $end), 'debut_utc');
        sort($times);
        self::assertSame(
            ['2026-10-19 07:00:00', '2026-10-26 08:00:00', '2026-10-28 08:00:00', '2026-11-04 10:30:00'],
            $times,
        );
    }

    public function testExplicitDatesUseTheirOwnTimezonesAndPeriodDurations(): void
    {
        $calendar = <<<'ICS'
        BEGIN:VCALENDAR
        VERSION:2.0
        PRODID:-//UniShare//FR
        BEGIN:VEVENT
        UID:explicit
        DTSTAMP:20261001T090000Z
        DTSTART;TZID=Europe/Paris:20261102T090000
        DTEND;TZID=Europe/Paris:20261102T100000
        RRULE:FREQ=WEEKLY;COUNT=2
        RDATE;TZID=Europe/Paris:20261207T100000,20261104T100000,20261106T110000
        RDATE;TZID=America/New_York:20261105T100000
        RDATE;VALUE=PERIOD:20261106T100000Z/20261106T120000Z,20261107T100000Z/PT2H30M
        RDATE;VALUE=PERIOD:20261109T080000Z/PT3H,20261110T100000Z/PT2H,20261111T100000Z/PT4H
        EXDATE:20261110T100000Z
        LOCATION:IUT de Haguenau
        END:VEVENT
        BEGIN:VEVENT
        UID:explicit
        DTSTAMP:20261001T090000Z
        RECURRENCE-ID:20261111T100000Z
        DTSTART:20261112T100000Z
        DTEND:20261112T110000Z
        LOCATION:IUT de Haguenau
        END:VEVENT
        END:VCALENDAR
        ICS;

        $rows = CalendarImport::parse(
            $calendar,
            new DateTimeImmutable('2026-11-01T00:00:00+01:00'),
            new DateTimeImmutable('2026-12-01T00:00:00+01:00'),
        );
        $times = array_column($rows, 'fin_utc', 'debut_utc');
        self::assertCount(count($times), $rows);
        self::assertSame(
            [
                '2026-11-02 08:00:00' => '2026-11-02 09:00:00',
                '2026-11-04 09:00:00' => '2026-11-04 10:00:00',
                '2026-11-05 15:00:00' => '2026-11-05 16:00:00',
                '2026-11-06 10:00:00' => '2026-11-06 12:00:00',
                '2026-11-07 10:00:00' => '2026-11-07 12:30:00',
                '2026-11-09 08:00:00' => '2026-11-09 11:00:00',
                '2026-11-12 10:00:00' => '2026-11-12 11:00:00',
            ],
            $times,
        );
    }

    public function testRescheduledCourseUsesItsOwnDurationToOverlapTheStartOfTheWindow(): void
    {
        $calendar = <<<'ICS'
        BEGIN:VCALENDAR
        VERSION:2.0
        PRODID:-//UniShare//FR
        BEGIN:VEVENT
        UID:rescheduled
        DTSTAMP:20261001T090000Z
        DTSTART;TZID=Europe/Paris:20261102T090000
        DTEND;TZID=Europe/Paris:20261102T100000
        RRULE:FREQ=WEEKLY;COUNT=2
        LOCATION:IUT de Haguenau
        END:VEVENT
        BEGIN:VEVENT
        UID:rescheduled
        DTSTAMP:20261001T090000Z
        RECURRENCE-ID;TZID=Europe/Paris:20261102T090000
        DTSTART;TZID=Europe/Paris:20261031T230000
        DURATION:PT3H
        LOCATION:IUT de Haguenau
        END:VEVENT
        END:VCALENDAR
        ICS;

        $rows = CalendarImport::parse(
            $calendar,
            new DateTimeImmutable('2026-11-01T00:30:00+01:00'),
            new DateTimeImmutable('2026-11-03T00:00:00+01:00'),
        );

        self::assertSame(['2026-11-01'], array_column($rows, 'date_locale'));
        self::assertSame(['2026-10-31 23:30:00'], array_column($rows, 'debut_utc'));
        self::assertSame(['2026-11-01 01:00:00'], array_column($rows, 'fin_utc'));
    }

    public function testUnsupportedRecurrenceRangeFailsInsteadOfKeepingOutdatedOccurrences(): void
    {
        $calendar = <<<'ICS'
        BEGIN:VCALENDAR
        VERSION:2.0
        PRODID:-//UniShare//FR
        BEGIN:VEVENT
        UID:range
        DTSTAMP:20261101T090000Z
        DTSTART:20261102T090000Z
        DTEND:20261102T100000Z
        RRULE:FREQ=WEEKLY;COUNT=4
        LOCATION:IUT Haguenau
        END:VEVENT
        BEGIN:VEVENT
        UID:range
        DTSTAMP:20261101T090000Z
        RECURRENCE-ID;RANGE=THISANDFUTURE:20261109T090000Z
        DTSTART:20261109T110000Z
        DTEND:20261109T120000Z
        LOCATION:IUT Haguenau
        END:VEVENT
        END:VCALENDAR
        ICS;

        $this->expectException(InvalidDataException::class);
        $this->expectExceptionMessage('Unsupported recurrence range THISANDFUTURE');
        CalendarImport::parse(
            $calendar,
            new DateTimeImmutable('2026-11-01T00:00:00Z'),
            new DateTimeImmutable('2026-12-01T00:00:00Z'),
        );
    }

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

    #[DataProvider('invalidCalendarMetadata')]
    public function testInvalidCalendarMetadataDoesNotLookLikeAnEmptyExport(string $metadata): void
    {
        $this->expectException(\UnexpectedValueException::class);
        CalendarImport::parse(
            "BEGIN:VCALENDAR\r\n" . $metadata . "END:VCALENDAR\r\n",
            new DateTimeImmutable('2026-11-01T00:00:00+01:00'),
            new DateTimeImmutable('2026-12-01T00:00:00+01:00'),
        );
    }

    public static function invalidCalendarMetadata(): iterable
    {
        yield 'no metadata' => [''];
        yield 'missing product' => ["VERSION:2.0\r\n"];
        yield 'missing version' => ["PRODID:-//UniShare//FR\r\n"];
        yield 'empty product' => ["VERSION:2.0\r\nPRODID:\r\n"];
        yield 'unsupported version' => ["VERSION:1.0\r\nPRODID:-//UniShare//FR\r\n"];
        yield 'duplicate version' => ["VERSION:2.0\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\n"];
        yield 'duplicate product' => ["VERSION:2.0\r\nPRODID:-//UniShare//FR\r\nPRODID:-//UniShare//FR\r\n"];
        yield 'second calendar' => [
            "VERSION:2.0\r\nPRODID:-//UniShare//FR\r\nEND:VCALENDAR\r\nBEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\n",
        ];
    }

    #[DataProvider('invalidEventDates')]
    public function testInvalidCivilDatesAreRejectedBeforeExpansion(string $properties): void
    {
        $this->expectException(InvalidDataException::class);
        CalendarImport::parse(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\nBEGIN:VEVENT\r\nUID:invalid-date\r\nLOCATION:Haguenau\r\n" .
                $properties .
                "END:VEVENT\r\nEND:VCALENDAR\r\n",
            new DateTimeImmutable('2026-11-01T00:00:00+01:00'),
            new DateTimeImmutable('2027-01-01T00:00:00+01:00'),
        );
    }

    public static function invalidEventDates(): iterable
    {
        $validStart = "DTSTART:20261119T080000Z\r\n";
        $validEnd = "DTEND:20261119T090000Z\r\n";
        $validTimes = $validStart . $validEnd;
        yield 'impossible start' => ["DTSTART:20261131T080000Z\r\nDTEND:20261131T090000Z\r\n"];
        yield 'impossible end' => [$validStart . "DTEND:20261131T090000Z\r\n"];
        yield 'out of range hour' => [$validStart . "DTEND:20261119T240000Z\r\n"];
        yield 'unknown start timezone' => ["DTSTART;TZID=UniShare-Unknown:20261119T080000\r\n" . $validEnd];
        yield 'unknown explicit period timezone' => [
            $validTimes . "RDATE;VALUE=PERIOD;TZID=UniShare-Unknown:20261120T080000/PT1H\r\n",
        ];
        yield 'all-day date' => ["DTSTART;VALUE=DATE:20260229\r\nDTEND;VALUE=DATE:20260302\r\n"];
        yield 'recurrence ID' => [$validTimes . "RECURRENCE-ID;TZID=Europe/Paris:20261131T080000\r\n"];
        yield 'rule until' => [$validTimes . "RRULE:FREQ=DAILY;UNTIL=20261131T080000Z\r\n"];
        yield 'exclusion' => [$validTimes . "EXDATE:20261120T080000Z,20261131T080000Z\r\n"];
        yield 'date-only exclusion of timed course' => [$validTimes . "EXDATE;VALUE=DATE:20261119\r\n"];
        yield 'explicit start' => [$validTimes . "RDATE:20261131T080000Z\r\n"];
        yield 'date-only recurrence of timed course' => [$validTimes . "RDATE;VALUE=DATE:20261120\r\n"];
        yield 'period start' => [$validTimes . "RDATE;VALUE=PERIOD:20261131T080000Z/PT1H\r\n"];
        yield 'period end' => [$validTimes . "RDATE;VALUE=PERIOD:20261120T080000Z/20261131T090000Z\r\n"];
        yield 'reversed end' => [$validStart . "DTEND:20261119T070000Z\r\n"];
        yield 'end equal to start' => [$validStart . "DTEND:20261119T080000Z\r\n"];
        yield 'end of a different date type' => [$validStart . "DTEND;VALUE=DATE:20261120\r\n"];
        yield 'date value labelled with time' => ["DTSTART:20261119\r\nDTEND;VALUE=DATE:20261120\r\n"];
        yield 'end and duration on the same event' => [$validTimes . "DURATION:PT1H\r\n"];
        yield 'zero duration' => [$validStart . "DURATION:PT0S\r\n"];
        yield 'negative duration' => [$validStart . "DURATION:-PT1H\r\n"];
        yield 'all-day duration in hours' => ["DTSTART;VALUE=DATE:20261119\r\nDURATION:PT24H\r\n"];
        yield 'reversed period' => [$validTimes . "RDATE;VALUE=PERIOD:20261120T080000Z/20261120T070000Z\r\n"];
    }

    public function testExclusionRemovesTheOnlyOccurrenceOfACourse(): void
    {
        $calendar = <<<'ICS'
        BEGIN:VCALENDAR
        VERSION:2.0
        PRODID:-//UniShare//FR
        BEGIN:VEVENT
        UID:excluded
        DTSTART:20261119T080000Z
        DTEND:20261119T090000Z
        EXDATE;TZID=Europe/Paris:20261119T090000
        LOCATION:Haguenau
        END:VEVENT
        END:VCALENDAR
        ICS;
        self::assertSame(
            [],
            CalendarImport::parse(
                $calendar,
                new DateTimeImmutable('2026-11-19T00:00:00+01:00'),
                new DateTimeImmutable('2026-11-20T00:00:00+01:00'),
            ),
        );
    }

    #[DataProvider('singleCourseAcrossClockChanges')]
    public function testUnrelatedExclusionDoesNotChangeTheCourseDuration(string $date, string $uid, string $end): void
    {
        $calendar =
            "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//UniShare//FR\nBEGIN:VEVENT\nUID:{$uid}\n" .
            "DTSTART;TZID=Europe/Paris:{$date}T010000\nDTEND;TZID=Europe/Paris:{$date}T040000\n" .
            "EXDATE;TZID=Europe/Paris:{$date}T120000\nLOCATION:Haguenau\nEND:VEVENT\nEND:VCALENDAR\n";
        $day = new DateTimeImmutable($date, new \DateTimeZone('Europe/Paris'));
        $rows = CalendarImport::parse($calendar, $day, $day->modify('+1 day'));

        self::assertCount(1, $rows);
        self::assertSame($end, $rows[0]['fin_utc']);
    }

    public static function singleCourseAcrossClockChanges(): iterable
    {
        yield 'spring' => ['20260329', 'spring-course', '2026-03-29 02:00:00'];
        yield 'autumn' => ['20261025', 'autumn-course', '2026-10-25 03:00:00'];
        yield 'zero identifier' => ['20261119', '0', '2026-11-19 03:00:00'];
    }

    public function testDuplicateMastersWithTheSameUidAreRejected(): void
    {
        $calendar = "BEGIN:VCALENDAR\nVERSION:2.0\nPRODID:-//UniShare//FR\n";
        foreach (['20261119', '20261120'] as $date) {
            $calendar .=
                "BEGIN:VEVENT\nUID:duplicated-master\nDTSTART:{$date}T080000Z\nDTEND:{$date}T090000Z\n" .
                "RRULE:FREQ=DAILY;COUNT=2\nLOCATION:Haguenau\nEND:VEVENT\n";
        }
        $this->expectException(InvalidDataException::class);
        CalendarImport::parse(
            $calendar . "END:VCALENDAR\n",
            new DateTimeImmutable('2026-11-19T00:00:00+01:00'),
            new DateTimeImmutable('2026-11-20T00:00:00+01:00'),
        );
    }

    public function testDefinedButUnresolvableTimezoneDoesNotUseTheRuntimeTimezone(): void
    {
        $calendar = <<<'ICS'
        BEGIN:VCALENDAR
        VERSION:2.0
        PRODID:-//UniShare//FR
        BEGIN:VTIMEZONE
        TZID:UniShare-Unresolvable
        X-LIC-LOCATION:UniShare-Unknown
        END:VTIMEZONE
        BEGIN:VEVENT
        UID:unknown-zone
        DTSTART;TZID=UniShare-Unresolvable:20261119T090000
        DTEND;TZID=UniShare-Unresolvable:20261119T120000
        LOCATION:Haguenau
        END:VEVENT
        END:VCALENDAR
        ICS;
        $this->expectException(InvalidDataException::class);
        CalendarImport::parse(
            $calendar,
            new DateTimeImmutable('2026-11-19T00:00:00+01:00'),
            new DateTimeImmutable('2026-11-20T00:00:00+01:00'),
        );
    }

    public function testFloatingTimesUseParisRegardlessOfTheRuntimeTimezone(): void
    {
        $calendar = <<<'ICS'
        BEGIN:VCALENDAR
        VERSION:2.0
        PRODID:-//UniShare//FR
        BEGIN:VEVENT
        UID:floating
        DTSTART:20261119T090000
        DTEND:20261119T120000
        LOCATION:Haguenau
        END:VEVENT
        END:VCALENDAR
        ICS;
        $runtimeTimezone = date_default_timezone_get();
        try {
            date_default_timezone_set('UTC');
            $rows = CalendarImport::parse(
                $calendar,
                new DateTimeImmutable('2026-11-19T00:00:00+01:00'),
                new DateTimeImmutable('2026-11-20T00:00:00+01:00'),
            );
        } finally {
            date_default_timezone_set($runtimeTimezone);
        }
        self::assertSame(['2026-11-19 08:00:00'], array_column($rows, 'debut_utc'));
        self::assertSame(['2026-11-19 11:00:00'], array_column($rows, 'fin_utc'));
    }

    #[DataProvider('invalidEventIdentifiers')]
    public function testEventsWithInvalidIdentifiersDoNotLookLikeAnEmptyExport(string $identifiers): void
    {
        $this->expectException(InvalidDataException::class);
        CalendarImport::parse(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//FR\r\nBEGIN:VEVENT\r\n" .
                $identifiers .
                "DTSTART:20261119T080000Z\r\nDTEND:20261119T090000Z\r\nLOCATION:Haguenau\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n",
            new DateTimeImmutable('2026-11-19T00:00:00+01:00'),
            new DateTimeImmutable('2026-11-20T00:00:00+01:00'),
        );
    }

    public static function invalidEventIdentifiers(): iterable
    {
        yield 'missing identifier' => [''];
        yield 'empty identifier' => ["UID:\r\n"];
        yield 'duplicate identifier' => ["UID:one\r\nUID:two\r\n"];
    }

    public function testCancelledOccurrenceWithoutStartStillRemovesTheOccurrence(): void
    {
        $calendar = <<<'ICS'
        BEGIN:VCALENDAR
        VERSION:2.0
        PRODID:-//UniShare//FR
        BEGIN:VEVENT
        UID:recurring
        DTSTAMP:20261101T090000Z
        DTSTART;TZID=Europe/Paris:20261119T090000
        DTEND;TZID=Europe/Paris:20261119T100000
        RRULE:FREQ=DAILY;COUNT=3
        LOCATION:Haguenau
        END:VEVENT
        BEGIN:VEVENT
        UID:recurring
        DTSTAMP:20261101T090000Z
        RECURRENCE-ID;TZID=Europe/Paris:20261120T090000
        STATUS:CANCELLED
        END:VEVENT
        BEGIN:VEVENT
        UID:cancelled
        DTSTAMP:20261101T090000Z
        STATUS:CANCELLED
        END:VEVENT
        END:VCALENDAR
        ICS;
        $rows = CalendarImport::parse(
            $calendar,
            new DateTimeImmutable('2026-11-19T00:00:00+01:00'),
            new DateTimeImmutable('2026-11-23T00:00:00+01:00'),
        );
        self::assertSame(['2026-11-19', '2026-11-21'], array_column($rows, 'date_locale'));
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

    public function testValidEventsWithoutCourseHoursDoNotCreatePresence(): void
    {
        $calendar = <<<'ICS'
        BEGIN:VCALENDAR
        VERSION:2.0
        PRODID:-//UniShare//FR
        BEGIN:VEVENT
        UID:whole-day
        DTSTART;VALUE=DATE:20261119
        DTEND;VALUE=DATE:20261120
        LOCATION:Haguenau
        END:VEVENT
        BEGIN:VEVENT
        UID:two-days
        DTSTART;VALUE=DATE:20261119
        DURATION:P2D
        LOCATION:Haguenau
        END:VEVENT
        BEGIN:VEVENT
        UID:instant
        DTSTART:20261119T080000Z
        LOCATION:Haguenau
        END:VEVENT
        END:VCALENDAR
        ICS;
        self::assertSame(
            [],
            CalendarImport::parse(
                $calendar,
                new DateTimeImmutable('2026-11-19T00:00:00+01:00'),
                new DateTimeImmutable('2026-11-20T00:00:00+01:00'),
            ),
        );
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

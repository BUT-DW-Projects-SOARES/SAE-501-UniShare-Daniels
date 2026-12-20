<?php

namespace App\Tests\Unit\Ade;

use App\Service\Ade\CalendarImport;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\InvalidDataException;

require_once __DIR__ . '/CalendarWindowTrait.php';

final class CalendarImportTest extends TestCase
{
    use CalendarWindowTrait;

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
}

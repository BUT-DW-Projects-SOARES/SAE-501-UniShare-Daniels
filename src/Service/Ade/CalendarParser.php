<?php

namespace App\Service\Ade;

use DateTimeImmutable;
use DateTimeZone;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\DateTimeParser;
use Sabre\VObject\InvalidDataException;
use Sabre\VObject\Property\ICalendar\DateTime as CalendarDate;
use Sabre\VObject\Property\ICalendar\Period;
use Sabre\VObject\Reader;
use Sabre\VObject\Recur\MaxInstancesExceededException;
use Sabre\VObject\Settings;
use Sabre\VObject\TimeZoneUtil;

final class CalendarParser
{
    /**
     * @return list<array{uid_ical: string, identifiant_occurrence: string, date_locale: string, debut_utc: string, fin_utc: string}>
     */
    public static function parse(string $contents, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $timezone = new DateTimeZone('Europe/Paris');
        $utc = new DateTimeZone('UTC');
        $start = $start->setTimezone($timezone);
        $end = $end->setTimezone($timezone);
        $expansionStart = $start;
        // Sabre accepte une fermeture absente ou ignore le contenu après la première fermeture.
        $contents = preg_replace('/\r?\n[ \t]/', '', $contents);
        if (
            !preg_match('/\nEND:VCALENDAR[ \t\r\n]*\z/i', $contents) ||
            preg_match_all('/^END:VCALENDAR[ \t\r]*$/im', $contents) !== 1
        ) {
            throw new \UnexpectedValueException();
        }
        $calendar = Reader::read($contents);
        if (
            !($calendar instanceof VCalendar) ||
            count($calendar->select('VERSION')) !== 1 ||
            (string) $calendar->VERSION !== '2.0' ||
            count($calendar->select('PRODID')) !== 1 ||
            trim((string) $calendar->PRODID) === ''
        ) {
            throw new \UnexpectedValueException();
        }

        $masterUids = [];
        foreach ($calendar->select('VEVENT') as $event) {
            $uid = (string) $event->UID;
            if (count($event->select('UID')) !== 1 || trim($uid) === '') {
                throw new InvalidDataException('Identifiant iCal manquant, vide ou répété');
            }
            if (!isset($event->{'RECURRENCE-ID'})) {
                if (isset($masterUids[$uid])) {
                    throw new InvalidDataException('Plusieurs événements maîtres portent le même identifiant iCal');
                }
                $masterUids[$uid] = true;
            }
            self::validateEventDates($calendar, $event);
            if (strtoupper((string) ($event->{'RECURRENCE-ID'}['RANGE'] ?? '')) === 'THISANDFUTURE') {
                throw new InvalidDataException('Unsupported recurrence range THISANDFUTURE');
            }
            if (self::isCancelled($event)) {
                if (!isset($event->DTSTART)) {
                    if (!isset($event->{'RECURRENCE-ID'})) {
                        $calendar->remove($event);
                        continue;
                    }
                    // Sabre a besoin d'un début pour supprimer cette occurrence.
                    $cancelledStart = clone $event->{'RECURRENCE-ID'};
                    $cancelledStart->name = 'DTSTART';
                    $event->add($cancelledStart);
                }
            } else {
                self::validateCourseTimes($event, $timezone);
            }
            if (isset($event->DTSTART, $event->DURATION) && !isset($event->DTEND)) {
                $from = $event->DTSTART->getDateTime($timezone);
                $duration = $event->DURATION->getDateInterval();
                if (isset($event->{'RECURRENCE-ID'}) && $event->DTSTART->hasTime()) {
                    // Sabre préfiltre les exceptions avec la durée du master si DTEND manque.
                    $event->DTEND = $from->add($duration)->setTimezone($utc)->format('Ymd\THis\Z');
                    unset($event->DURATION);
                    continue;
                }
                // L'expansion retire les fuseaux, mais P1D suit le jour civil du départ.
                $event->{'X-UNISHARE-DURATION-TIMEZONE'} = $from->getTimezone()->getName();
                if (!$duration->invert && $duration->d > 0) {
                    // Sabre préfiltre les récurrences avec la durée réelle du premier cours.
                    $expansionStart = min($expansionStart, $start->sub($duration)->modify('-1 day'));
                }
            }
        }

        self::normalizeExplicitDates($calendar, $timezone, $utc);
        $rows = [];
        foreach ($calendar->expand($expansionStart, $end, $timezone)->select('VEVENT') as $event) {
            if (
                !isset($event->UID, $event->DTSTART) ||
                (!isset($event->DTEND) && !isset($event->DURATION)) ||
                self::isCancelled($event) ||
                !$event->DTSTART->hasTime()
            ) {
                continue;
            }
            $from = $event->DTSTART->getDateTime($timezone)->setTimezone($timezone);
            // Sabre laisse les exclusions des événements sans récurrence à l'appelant.
            if (
                !isset($event->{'RECURRENCE-ID'}) &&
                isset(self::excludedDates($event, $timezone)[$from->getTimestamp()])
            ) {
                continue;
            }
            $until = isset($event->DTEND)
                ? $event->DTEND->getDateTime($timezone)->setTimezone($timezone)
                : $from
                    ->setTimezone(new DateTimeZone((string) $event->{'X-UNISHARE-DURATION-TIMEZONE'}))
                    ->add($event->DURATION->getDateInterval())
                    ->setTimezone($timezone);
            if ($until <= $from || $until <= $start || $from >= $end) {
                continue;
            }
            $uid = hash('sha256', (string) $event->UID);
            $occurrence = isset($event->{'RECURRENCE-ID'}) ? (string) $event->{'RECURRENCE-ID'} : $from->format('c');
            // Une nuit peut couvrir deux jours de présence, même lors du changement d'heure.
            for (
                $blockStart = max($from, $start);
                $blockStart < $until && $blockStart < $end;
                $blockStart = $blockEnd
            ) {
                $midnight = $blockStart->modify('tomorrow')->setTime(0, 0);
                $blockEnd = min($midnight, $until, $end);
                $date = $blockStart->format('Y-m-d');
                $identity = hash('sha256', $occurrence . '|' . $date);
                $rows[$uid . $identity] = [
                    'uid_ical' => $uid,
                    'identifiant_occurrence' => $identity,
                    'date_locale' => $date,
                    'debut_utc' => $blockStart->setTimezone($utc)->format('Y-m-d H:i:s'),
                    'fin_utc' => $blockEnd->setTimezone($utc)->format('Y-m-d H:i:s'),
                ];
            }
        }

        return array_values($rows);
    }

    private static function validateEventDates(VCalendar $calendar, VEvent $event): void
    {
        $startDate = $event->DTSTART;
        foreach (['DTSTART', 'DTEND', 'RECURRENCE-ID', 'EXDATE', 'RDATE'] as $name) {
            foreach ($event->select($name) as $property) {
                if (
                    in_array($name, ['EXDATE', 'RDATE'], true) &&
                    $startDate instanceof CalendarDate &&
                    $startDate->hasTime() !==
                        ($property instanceof Period || ($property instanceof CalendarDate && $property->hasTime()))
                ) {
                    throw new InvalidDataException(
                        'Date de répétition ou d’exclusion iCal incompatible avec son début',
                    );
                }
                if (isset($property['TZID'])) {
                    // Un fuseau inconnu ne doit pas hériter du réglage PHP.
                    try {
                        TimeZoneUtil::getTimeZone((string) $property['TZID'], $calendar, true);
                    } catch (\Exception $error) {
                        throw new InvalidDataException('Fuseau iCal inconnu', previous: $error);
                    }
                }
                foreach ($property->getParts() as $value) {
                    if ($property instanceof Period) {
                        [$start, $end] = self::periodParts($value);
                        self::validateCivilDate($start);
                        if (!preg_match('/^[+-]?P/', $end)) {
                            self::validateCivilDate($end);
                        }
                        continue;
                    }
                    self::validateCivilDate($value);
                    if ($property instanceof CalendarDate && $property->hasTime() !== str_contains($value, 'T')) {
                        throw new InvalidDataException('Type de date iCal incohérent');
                    }
                }
            }
        }
        foreach ($event->select('RRULE') as $rule) {
            $parts = $rule->getParts();
            if (isset($parts['UNTIL'])) {
                self::validateCivilDate($parts['UNTIL']);
            }
        }
    }

    private static function validateCivilDate(mixed $value): void
    {
        // Vérifier le jour civil avant que PHP normalise les dates impossibles.
        if (
            !is_string($value) ||
            !preg_match('/\A(\d{4})(\d{2})(\d{2})(?:T(?:[01]\d|2[0-3])[0-5]\d[0-5]\dZ?)?\z/', $value, $date) ||
            !checkdate((int) $date[2], (int) $date[3], (int) $date[1])
        ) {
            throw new InvalidDataException('Date iCal invalide');
        }
    }

    private static function isCancelled(VEvent $event): bool
    {
        return strtoupper((string) $event->STATUS) === 'CANCELLED';
    }

    private static function validateCourseTimes(VEvent $event, DateTimeZone $timezone): void
    {
        $start = $event->DTSTART;
        $end = $event->DTEND;
        $duration = $event->DURATION;
        if (
            !($start instanceof CalendarDate) ||
            count($event->select('DTSTART')) !== 1 ||
            count($start->getParts()) !== 1 ||
            count($event->select('DTEND')) > 1 ||
            count($event->select('DURATION')) > 1 ||
            ($end !== null && $duration !== null)
        ) {
            throw new InvalidDataException('Bornes du cours iCal incohérentes');
        }
        $from = $start->getDateTime($timezone);
        if (
            $end !== null &&
            (!($end instanceof CalendarDate) ||
                count($end->getParts()) !== 1 ||
                $start->hasTime() !== $end->hasTime() ||
                $end->getDateTime($timezone) <= $from)
        ) {
            throw new InvalidDataException('Fin du cours iCal incompatible avec son début');
        }
        if (
            $duration !== null &&
            ((!$start->hasTime() && !preg_match('/^\+?P\d+[DW]$/D', (string) $duration)) ||
                $from->add($duration->getDateInterval()) <= $from)
        ) {
            throw new InvalidDataException('Durée du cours iCal incohérente');
        }
    }

    private static function normalizeExplicitDates(VCalendar $calendar, DateTimeZone $timezone, DateTimeZone $utc): void
    {
        $masters = $overrides = [];
        foreach ($calendar->select('VEVENT') as $event) {
            $uid = (string) $event->UID;
            if (isset($event->{'RECURRENCE-ID'})) {
                $id = $event->{'RECURRENCE-ID'}->getDateTime($timezone)->getTimestamp();
                $overrides[$uid][$id] = true;
            } elseif (isset($event->DTSTART, $event->RDATE) && $event->DTSTART->hasTime()) {
                $masters[] = $event;
            }
        }
        foreach ($masters as $event) {
            $masterStart = $event->DTSTART->getDateTime($timezone);
            $checkPeriods = !self::isCancelled($event);
            $seconds = isset($event->DTEND)
                ? $event->DTEND->getDateTime($timezone)->getTimestamp() - $masterStart->getTimestamp()
                : 0;
            $duration = isset($event->DTEND) ? null : $event->DURATION?->getDateInterval();
            $excluded = ($overrides[(string) $event->UID] ?? []) + self::excludedDates($event, $timezone);

            $instances = [];
            foreach ($event->select('RDATE') as $explicit) {
                if ($explicit instanceof Period) {
                    $zone = isset($explicit['TZID'])
                        ? TimeZoneUtil::getTimeZone((string) $explicit['TZID'], $calendar)
                        : $timezone;
                    foreach ($explicit->getParts() as $part) {
                        [$from, $until] = self::readPeriod($part, $zone);
                        if ($checkPeriods && $until <= $from) {
                            throw new InvalidDataException('Fin de la période iCal incompatible avec son début');
                        }
                        $instances[$from->getTimestamp()] = [$from, $until];
                    }
                    continue;
                }
                foreach ($explicit->getDateTimes($timezone) as $from) {
                    $until =
                        $duration === null
                            ? $from->setTimestamp($from->getTimestamp() + $seconds)
                            : $from->setTimezone($masterStart->getTimezone())->add($duration);
                    $instances[$from->getTimestamp()] ??= [$from, $until];
                }
            }

            // Sabre privilégie RDATE. Les exceptions explicites complètent la règle avec leur propre durée.
            unset($event->RDATE);
            $event->RRULE ??= 'FREQ=DAILY;COUNT=1';
            $instances = array_diff_key($instances, $excluded);
            if (Settings::$maxRecurrences !== -1 && count($instances) > Settings::$maxRecurrences) {
                throw new MaxInstancesExceededException(
                    'Recurring events are only allowed to generate ' . Settings::$maxRecurrences,
                );
            }
            foreach ($instances as [$from, $until]) {
                $start = $from->setTimezone($utc)->format('Ymd\THis\Z');
                $calendar->add(
                    'VEVENT',
                    [
                        'UID' => (string) $event->UID,
                        'RECURRENCE-ID' => $start,
                        'DTSTART' => $start,
                        'DTEND' => $until->setTimezone($utc)->format('Ymd\THis\Z'),
                        'STATUS' => (string) $event->STATUS,
                    ],
                    false,
                );
            }
        }
    }

    /** @return array<int, true> */
    private static function excludedDates(VEvent $event, DateTimeZone $timezone): array
    {
        $excluded = [];
        foreach ($event->select('EXDATE') as $exception) {
            foreach ($exception->getDateTimes($timezone) as $date) {
                $excluded[$date->getTimestamp()] = true;
            }
        }

        return $excluded;
    }

    /** @return array{string, string} */
    private static function periodParts(string $period): array
    {
        $parts = explode('/', $period, 2);
        if (count($parts) !== 2) {
            throw new InvalidDataException('Malformed RDATE period');
        }
        return $parts;
    }

    /** @return array{DateTimeImmutable, DateTimeImmutable} */
    private static function readPeriod(string $period, DateTimeZone $zone): array
    {
        [$start, $end] = self::periodParts($period);
        $from = DateTimeParser::parseDateTime($start, $zone);
        $until = preg_match('/^[+-]?P/', $end)
            ? $from->add(DateTimeParser::parseDuration($end))
            : DateTimeParser::parseDateTime($end, $zone);

        return [$from, $until];
    }
}

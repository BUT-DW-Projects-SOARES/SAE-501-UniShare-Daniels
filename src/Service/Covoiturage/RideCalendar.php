<?php

namespace App\Service\Covoiturage;

use DateTimeImmutable;

final class RideCalendar
{
    public function __construct(private readonly RideService $rides) {}

    public function build(int $id, string $date, string $mode, string $from, string $to): array
    {
        $now = $this->rides->now();
        $selected = RideRules::parseDate($date) ?? $now->setTime(0, 0);
        $mode = in_array($mode, ['jour', 'personnalise', 'semaine', 'planning', 'mois'], true) ? $mode : 'semaine';
        $calendar = self::calendarPeriod($selected, $mode, $from, $to);
        $selected = $calendar['selected'];
        $date = $selected->format('Y-m-d');
        if ($mode === 'planning') {
            $week = $this->rides->week($calendar['weekStart'], $calendar['weekEnd'], $id, $now);
            foreach ($calendar['calendarDays'] as $index => $day) {
                $key = $day['date'];
                $calendar['calendarDays'][$index] += [
                    'groups' => $this->groupOffers($week['offers'][$key] ?? []),
                    'canPropose' =>
                        $this->rides->isUpcoming($key, '23:59', $now) && count($week['engaged'][$key] ?? []) < 2,
                ];
            }

            return [...$calendar, 'date' => $date, 'today' => $now->format('Y-m-d')];
        }

        return [
            'date' => $date,
            'day' => $this->selectedDay($selected, $id, $now),
            ...$calendar,
            'today' => $now->format('Y-m-d'),
            ...$this->proposalTimes($selected, $now),
        ];
    }

    /** Calcule les deux horaires avec la même heure de référence que les disponibilités. */
    private function proposalTimes(DateTimeImmutable $selected, DateTimeImmutable $now): array
    {
        $date = $selected->format('Y-m-d');
        $roundTrip = $this->rides->isUpcoming($date, '23:58', $now);
        $departure = $this->rides->isUpcoming($date, '07:15', $now) ? '07:15' : '';
        $return = $this->rides->isUpcoming($date, '17:15', $now) ? '17:15' : '';
        $minimum = null;
        $last = $selected->setTime(23, 59);

        // Un minimum local serait ambigu le jour du changement d'heure.
        if ($date === $now->format('Y-m-d') && $now < $last && $selected->getOffset() === $last->getOffset()) {
            $minimum = $now->modify('+1 minute')->format('H:i');
            if ($departure === '') {
                // Réserver la dernière minute au retour tant que deux départs restent possibles.
                $limit = $roundTrip ? $selected->setTime(23, 58) : $last;
                $outbound = min($now->modify('+5 minutes'), $limit);
                $departure = $outbound->format('H:i');
                if ($return <= $departure) {
                    $return = min($outbound->modify('+5 minutes'), $last)->format('H:i');
                }
            }
        }

        return [
            'proposalMinimum' => $minimum,
            'defaultDeparture' => $departure,
            'defaultReturn' => $return,
            'canProposeRoundTrip' => $roundTrip,
        ];
    }

    private static function calendarPeriod(DateTimeImmutable $selected, string $mode, string $from, string $to): array
    {
        $start = match ($mode) {
            'mois' => $selected->modify('first day of this month'),
            'semaine', 'planning' => $selected->modify('monday this week'),
            default => $selected,
        };
        $end = match ($mode) {
            'mois' => $start->modify('last day of this month'),
            'semaine', 'planning', 'personnalise' => $start->modify('+6 days'),
            default => $start,
        };
        if ($mode === 'personnalise') {
            $from = RideRules::parseDate($from);
            $to = RideRules::parseDate($to);
            if ($from && $to && $to >= $from) {
                $start = $from;
                $end = min($to, $start->modify('+30 days'));
                if ($selected < $start || $selected > $end) {
                    $selected = $start;
                }
            }
        }

        $days = [];
        $shortNames = ['Lun.', 'Mar.', 'Mer.', 'Jeu.', 'Ven.', 'Sam.', 'Dim.'];
        for ($day = $start; $day <= $end; $day = $day->modify('+1 day')) {
            $days[] = [
                'date' => $day->format('Y-m-d'),
                'label' => self::dateLabel($day),
                'weekday' => $day->format('w'),
                'short' => $shortNames[(int) $day->format('N') - 1] . ' ' . $day->format('j'),
            ];
        }

        $range = $mode === 'personnalise' ? ['du' => $start->format('Y-m-d'), 'au' => $end->format('Y-m-d')] : [];
        $step = $mode === 'mois' ? '1 month' : $start->diff($end)->days + 1 . ' days';
        $navigation = [];
        foreach (['previous' => '-', 'next' => '+'] as $key => $sign) {
            $offset = $sign . $step;
            // Partir du premier du mois évite que le 31 janvier avance jusqu'en mars.
            $destination = $mode === 'mois' ? $start->modify($offset) : $selected->modify($offset);
            $navigation[$key] = ['vue' => $mode, 'date' => $destination->format('Y-m-d')];
            if ($range) {
                $navigation[$key] += [
                    'du' => $start->modify($offset)->format('Y-m-d'),
                    'au' => $end->modify($offset)->format('Y-m-d'),
                ];
            }
        }

        return [
            'selected' => $selected,
            'mode' => $mode,
            'range' => $range,
            'calendarDays' => $days,
            'weekStart' => $start->format('Y-m-d'),
            'weekEnd' => $end->format('Y-m-d'),
            'weekStartLabel' => self::dateLabel($start, false) . ' ' . $start->format('Y'),
            'weekEndLabel' => self::dateLabel($end, false) . ' ' . $end->format('Y'),
            'previous' => $navigation['previous'],
            'next' => $navigation['next'],
        ];
    }

    private function selectedDay(DateTimeImmutable $selected, int $id, DateTimeImmutable $now): array
    {
        $date = $selected->format('Y-m-d');
        $teachers = $this->rides->presence($date, $id);
        $firstMinute = $teachers ? min(array_column($teachers, 'first')) : 420;
        $lastMinute = $teachers ? max(array_column($teachers, 'last')) : 1200;
        $axisFirst = (int) floor($firstMinute / 60) * 60;
        $axisLast = max($axisFirst + 60, (int) ceil($lastMinute / 60) * 60);
        $percentage = static fn(int $minutes): float => round(($minutes * 100) / ($axisLast - $axisFirst), 3);
        $own = $teachers[$id] ?? null;
        foreach ($teachers as &$teacher) {
            $teacher['first_label'] = sprintf('%02d h %02d', intdiv($teacher['first'], 60), $teacher['first'] % 60);
            $teacher['last_label'] = sprintf('%02d h %02d', intdiv($teacher['last'], 60), $teacher['last'] % 60);
            $teacher['track_left'] = $percentage($teacher['first'] - $axisFirst);
            $teacher['track_width'] = $percentage($teacher['last'] - $teacher['first']);
            $teacher['delays'] = [];
            if ($own && $teacher['id'] !== $id) {
                foreach (['first', 'last'] as $edge) {
                    $width = abs($own[$edge] - $teacher[$edge]);
                    if ($width > 0) {
                        $teacher['delays'][] = [
                            'left' => $percentage(min($own[$edge], $teacher[$edge]) - $axisFirst),
                            'width' => $percentage($width),
                        ];
                    }
                }
            }
        }
        unset($teacher);
        $engaged = $this->rides->engagedDirections($id, $date, now: $now);
        $offers = $this->rides->offers($date, $id, $teachers, $now, $engaged);
        foreach ($offers as $offer) {
            $driverId = (int) $offer['conducteur_id'];
            if (isset($teachers[$driverId]) && $offer['upcoming']) {
                if ($offer['booked']) {
                    $teachers[$driverId]['joined_directions'][] = $offer['sens'];
                }
                if ($offer['recommended']) {
                    $teachers[$driverId]['recommended_directions'][] = $offer['sens'];
                }
            }
        }

        $offerGroups = $this->groupOffers($offers);
        foreach ($offerGroups as $group) {
            if (isset($group['aller'], $group['retour'], $teachers[$group['aller']['conducteur_id']])) {
                $teachers[$group['aller']['conducteur_id']]['ride_anchor'] = 'covoiturage-' . $group['aller']['id'];
            }
        }
        $proposalDirections = $this->rides->isUpcoming($date, '23:59', $now)
            ? array_diff(['aller', 'retour'], $engaged)
            : [];

        return [
            'date' => $date,
            'label' => self::dateLabel($selected),
            'teachers' => $teachers,
            'own' => $teachers[$id] ?? null,
            'offerGroups' => $offerGroups,
            ...$proposalDirections ? $this->rides->proposalCandidates($date, $id, $teachers, $now) : [],
            'proposalDirections' => $proposalDirections,
            'axisFirst' => self::axisLabel($axisFirst),
            'axisMiddle' => self::axisLabel(intdiv($axisFirst + $axisLast, 2)),
            'axisLast' => self::axisLabel($axisLast),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function groupOffers(array $offers): array
    {
        $groups = [];
        foreach ($offers as $offer) {
            $driver = $offer['conducteur_id'];
            $key = $driver . ':' . $offer['date_locale'];
            $groups[$key][] = $offer;
        }
        $cards = [];
        foreach ($groups as $group) {
            if (count($group) === 2 && $group[0]['sens'] !== $group[1]['sens']) {
                $cards[] = array_column($group, null, 'sens');
                continue;
            }
            foreach ($group as $offer) {
                $cards[] = [$offer['sens'] => $offer];
            }
        }

        return $cards;
    }

    private static function axisLabel(int $minutes): string
    {
        return sprintf('%d h', intdiv($minutes, 60)) . ($minutes % 60 === 0 ? '' : sprintf(' %02d', $minutes % 60));
    }

    public static function dateLabel(DateTimeImmutable $day, bool $withWeekday = true): string
    {
        $months = [
            1 => 'janvier',
            'février',
            'mars',
            'avril',
            'mai',
            'juin',
            'juillet',
            'août',
            'septembre',
            'octobre',
            'novembre',
            'décembre',
        ];
        $names = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];

        $date = $day->format('j') . ' ' . $months[(int) $day->format('n')];
        return $withWeekday ? $names[(int) $day->format('w')] . ' ' . $date : $date;
    }
}

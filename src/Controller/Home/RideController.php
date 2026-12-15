<?php

namespace App\Controller\Home;

use App\Security\User;
use App\Service\Common\PageView;
use App\Service\Covoiturage\RideHistory;
use App\Service\Covoiturage\RideService;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** Délègue les réservations au service transactionnel pour éviter les doubles inscriptions. */
final class RideController
{
    public function __construct(
        private readonly RideService $rides,
        private readonly PageView $view,
        private readonly Security $security,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    #[Route('/calendrier', name: 'unishare_calendar', methods: ['GET'])]
    public function calendar(Request $request): Response
    {
        $date = $request->query->getString('date');
        $now = $this->rides->now();
        $selected = self::parseDate($date) ?? $now->setTime(0, 0);
        $id = $this->user()->getId();
        $mode = $request->query->getString('vue', 'semaine');
        $mode = in_array($mode, ['jour', 'personnalise', 'semaine', 'planning', 'mois'], true) ? $mode : 'semaine';
        $calendar = self::calendarPeriod($selected, $mode, $request);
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

            return $this->view->render($request, 'calendar/index', [
                ...$calendar,
                'date' => $date,
                'today' => $now->format('Y-m-d'),
            ]);
        }

        $minimum = $suggestedDeparture = $suggestedReturn = null;
        if ($date === $now->format('Y-m-d') && $selected->getOffset() === $selected->setTime(23, 59)->getOffset()) {
            $nextMinute = $now->modify('+1 minute');
            if ($nextMinute->format('Y-m-d') === $date) {
                $minimum = $nextMinute->format('H:i');
                $suggestedDeparture = min($now->modify('+5 minutes'), $selected->setTime(23, 59))->format('H:i');
                $suggestedReturn = min($now->modify('+10 minutes'), $selected->setTime(23, 59))->format('H:i');
            }
        }

        return $this->view->render($request, 'calendar/index', [
            'date' => $date,
            'day' => $this->selectedDay($selected, $id, $now),
            ...$calendar,
            'today' => $now->format('Y-m-d'),
            'proposalMinimum' => $minimum,
            'defaultDeparture' => $this->rides->isUpcoming($date, '07:15', $now) ? '07:15' : $suggestedDeparture ?? '',
            'defaultReturn' => $this->rides->isUpcoming($date, '17:15', $now) ? '17:15' : $suggestedReturn ?? '',
            'canProposeRoundTrip' => $this->rides->isUpcoming($date, '23:58', $now),
        ]);
    }

    private static function calendarPeriod(DateTimeImmutable $selected, string $mode, Request $request): array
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
            $from = self::parseDate($request->query->getString('du'));
            $to = self::parseDate($request->query->getString('au'));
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

    private static function parseDate(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Europe/Paris'));
        return $date && $date->format('Y-m-d') === $value ? $date : null;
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
        $offers = $this->rides->offers($date, $id, $teachers, $now);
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
            ? array_diff(['aller', 'retour'], $this->rides->engagedDirections($id, $date))
            : [];

        return [
            'date' => $date,
            'label' => self::dateLabel($selected),
            'teachers' => $teachers,
            'own' => $teachers[$id] ?? null,
            'offerGroups' => $offerGroups,
            ...$proposalDirections ? $this->rides->proposalCandidates($date, $id, $teachers) : [],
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

    private static function dateLabel(DateTimeImmutable $day, bool $withWeekday = true): string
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

    #[Route('/trajets', name: 'unishare_trips', methods: ['GET'])]
    public function mine(Request $request, RideHistory $rideHistory): Response
    {
        $now = $this->rides->now();
        $userId = $this->user()->getId();
        $cutoff = $rideHistory->personalCutoff($userId);
        $active = $history = $invitations = [];
        $canCleanHistory = false;
        $cleanupCutoff = $now->format('Y-m-d H:i:s');
        foreach ($this->rides->myRides($userId) as $ride) {
            $date = new DateTimeImmutable($ride['date_locale'], new DateTimeZone('Europe/Paris'));
            $ride['date_label'] = self::dateLabel($date, false) . ' ' . $date->format('Y');
            if ($ride['reservation_status'] === 'invitee') {
                if (
                    $ride['statut'] === 'ouvert' &&
                    $this->rides->isUpcoming($ride['date_locale'], $ride['heure_depart'], $now)
                ) {
                    $invitations[] = $ride;
                }
                continue;
            }
            if (
                $ride['statut'] === 'ouvert' &&
                ($ride['conducteur_id'] == $userId || $ride['reservation_status'] === 'active') &&
                $this->rides->isUpcoming($ride['date_locale'], $ride['heure_depart'], $now)
            ) {
                $active[] = $ride;
            } elseif ($ride['date_locale'] . ' ' . $ride['heure_depart'] > $cutoff) {
                $history[] = $ride;
                $canCleanHistory =
                    $canCleanHistory || $ride['date_locale'] . ' ' . $ride['heure_depart'] <= $cleanupCutoff;
            }
        }

        return $this->view->render(
            $request,
            'trips/index',
            compact('active', 'history', 'invitations', 'canCleanHistory'),
        );
    }

    #[Route('/trajets/nettoyer', name: 'unishare_trips_clean', methods: ['POST'])]
    public function cleanHistory(Request $request, RideHistory $rideHistory): Response
    {
        $this->checkCsrf($request, 'trips_clean');
        $rideHistory->cleanForUser($this->user()->getId(), $this->rides->now());
        $request->getSession()->getFlashBag()->add('ride_success', 'Les anciens trajets ont été masqués.');

        return new RedirectResponse($this->urls->generate('unishare_trips'), Response::HTTP_SEE_OTHER);
    }

    #[Route('/trajets/proposer', name: 'unishare_trip_propose', methods: ['POST'])]
    public function propose(Request $request): Response
    {
        $this->checkCsrf($request, 'trip_propose');
        $date = $request->request->getString('date');
        try {
            $direction = $request->request->getString('direction');
            $time = $request->request->getString('departure');
            $invitees = $request->request->all('invitees');
            $role = $request->request->getString('role');
            $note = $request->request->getString('note');
            $recipient = trim($note) === '' ? 'all' : $request->request->getString('recipient');
            if ($role === 'passenger') {
                $this->rides->proposeAsPassenger(
                    $this->user()->getId(),
                    filter_var($request->request->getString('driver_id'), FILTER_VALIDATE_INT) ?: 0,
                    $date,
                    $direction,
                    $time,
                    $request->request->getString('return_time'),
                    $request->request->getInt('capacity'),
                    $invitees,
                    $note,
                    $recipient,
                );
            } elseif ($role !== 'driver') {
                throw new \DomainException('Choisissez votre rôle.');
            } elseif ($direction === 'aller_retour') {
                $this->rides->proposeRoundTrip(
                    $this->user()->getId(),
                    $date,
                    $time,
                    $request->request->getString('return_time'),
                    $request->request->getInt('capacity'),
                    $invitees,
                    $note,
                    $recipient,
                );
            } else {
                $this->rides->propose(
                    $this->user()->getId(),
                    $date,
                    $direction,
                    $time,
                    $request->request->getInt('capacity'),
                    $invitees,
                    $note,
                    $recipient,
                );
            }
            $request
                ->getSession()
                ->getFlashBag()
                ->add(
                    'ride_success',
                    $direction === 'aller_retour'
                        ? 'Vos covoiturages aller et retour ont été publiés. Les réservations restent séparées par sens.'
                        : 'Votre covoiturage a été publié.',
                );
        } catch (\DomainException $exception) {
            $request->getSession()->getFlashBag()->add('ride_error', $exception->getMessage());
        } catch (RetryableException) {
            $request
                ->getSession()
                ->getFlashBag()
                ->add('ride_error', 'Les places sont momentanément occupées. Réessayez.');
        }

        return new RedirectResponse(
            $this->urls->generate('unishare_calendar', ['date' => $date]),
            Response::HTTP_SEE_OTHER,
        );
    }

    #[Route(
        '/trajets/{id}/{action}',
        name: 'unishare_trip_action',
        requirements: ['id' => '[1-9][0-9]{0,9}', 'action' => 'rejoindre|quitter|annuler|accepter|refuser'],
        methods: ['POST'],
    )]
    public function action(Request $request, int $id, string $action): Response
    {
        $this->checkCsrf($request, 'trip_' . $action . '_' . $id);
        $flash = $request->getSession()->getFlashBag();
        try {
            $userId = $this->user()->getId();
            $recipient = $request->request->getString('recipient');
            $changed = match ($action) {
                'annuler' => $this->rides->cancel($userId, $id),
                'accepter', 'refuser' => $this->rides->changeReservation(
                    $userId,
                    $id,
                    $action === 'accepter',
                    $request->request->getString('comment'),
                    invitation: true,
                    recipient: $recipient,
                ),
                'rejoindre' => $request->request->has('join_direction')
                    ? $this->rides->joinProposal(
                        $userId,
                        $id,
                        $request->request->getString('join_direction'),
                        $request->request->getString('comment'),
                        $recipient,
                        $request->request->all('trip_ids'),
                    )
                    : $this->rides->changeReservation(
                        $userId,
                        $id,
                        true,
                        $request->request->getString('comment'),
                        recipient: $recipient,
                    ),
                'quitter' => $this->rides->changeReservation($userId, $id, false),
            };
            $message = match ($action) {
                'accepter' => $changed
                    ? 'Invitation acceptée. Votre place est confirmée.'
                    : 'Cette invitation n’est plus en attente.',
                'refuser' => $changed
                    ? 'Invitation refusée. La place a été libérée.'
                    : 'Cette invitation n’est plus en attente.',
                'rejoindre' => $changed ? 'Votre place est réservée.' : 'Vous avez déjà réservé une place.',
                'quitter' => $changed
                    ? 'Votre réservation a été annulée.'
                    : 'Vous n’avez plus de réservation sur ce trajet.',
                'annuler' => $changed ? 'Votre covoiturage a été annulé.' : 'Votre covoiturage était déjà annulé.',
            };
            $flash->add('ride_success', $message);
        } catch (\DomainException $exception) {
            $flash->add('ride_error', $exception->getMessage());
        } catch (RetryableException) {
            $flash->add('ride_error', 'Le trajet est momentanément occupé. Réessayez.');
        }

        $query = $request->query->all();
        $url =
            ($query['return_to'] ?? null) === 'calendar'
                ? $this->urls->generate(
                    'unishare_calendar',
                    array_filter(array_intersect_key($query, array_flip(['date', 'vue', 'du', 'au'])), 'is_string'),
                )
                : $this->urls->generate('unishare_trips');

        return new RedirectResponse($url, Response::HTTP_SEE_OTHER);
    }

    #[Route(
        '/trajets/{id}/modifier',
        name: 'unishare_trip_edit',
        requirements: ['id' => '[1-9][0-9]{0,9}'],
        methods: ['POST'],
    )]
    public function edit(Request $request, int $id): Response
    {
        $this->checkCsrf($request, 'trip_modifier_' . $id);
        $flash = $request->getSession()->getFlashBag();
        try {
            $changed = $this->rides->edit(
                $id,
                $request->request->getString('date'),
                $request->request->getString('direction'),
                $request->request->getString('departure'),
                $request->request->getInt('capacity'),
                $this->user()->getId(),
            );
            $flash->add('ride_success', $changed ? 'Votre trajet a été modifié.' : 'Votre trajet n’a pas changé.');
        } catch (\DomainException $error) {
            $flash->add('ride_error', $error->getMessage());
        } catch (RetryableException) {
            $flash->add('ride_error', 'Le trajet est momentanément occupé. Réessayez.');
        }

        return new RedirectResponse($this->urls->generate('unishare_trips'), Response::HTTP_SEE_OTHER);
    }

    #[Route(
        '/trajets/{id}/contacter',
        name: 'unishare_trip_contact',
        requirements: ['id' => '[1-9][0-9]{0,9}'],
        methods: ['POST'],
    )]
    public function contact(Request $request, int $id): Response
    {
        $this->checkCsrf($request, 'trip_contacter_' . $id);
        $flash = $request->getSession()->getFlashBag();
        try {
            $recipient = $request->request->getString('recipient');
            $this->rides->contact($this->user()->getId(), $id, $request->request->getString('comment'), $recipient);
            $flash->add(
                'ride_success',
                $recipient === 'all'
                    ? 'Votre message a été envoyé à tous les autres participants confirmés.'
                    : 'Votre message a été envoyé.',
            );
        } catch (\DomainException $error) {
            $flash->add('ride_error', $error->getMessage());
        } catch (RetryableException) {
            $flash->add('ride_error', 'Le trajet est momentanément occupé. Réessayez.');
        }

        return new RedirectResponse($this->urls->generate('unishare_trips'), Response::HTTP_SEE_OTHER);
    }

    private function user(): User
    {
        $user = $this->security->getUser();
        if (!($user instanceof User)) {
            throw new AccessDeniedHttpException();
        }

        return $user;
    }

    private function checkCsrf(Request $request, string $intent): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken($intent, $request->request->getString('_csrf_token')))) {
            throw new AccessDeniedHttpException('Le formulaire a expiré. Rechargez la page.');
        }
    }
}

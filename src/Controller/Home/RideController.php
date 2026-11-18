<?php

namespace App\Controller\Home;

use App\Security\User;
use App\Service\Common\PageView;
use App\Service\Covoiturage\RideService;
use App\Service\Presence\IutPresence;
use DateTimeImmutable;
use DateTimeZone;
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
        private readonly IutPresence $iutPresence,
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
        $selected = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Europe/Paris'));
        if (!$selected || $selected->format('Y-m-d') !== $date) {
            $selected = $now->setTime(0, 0);
        }
        $date = $selected->format('Y-m-d');
        $id = $this->user()->getId();
        $currentPresence = $this->iutPresence->current();
        $monday = $selected->modify('-' . ((int) $selected->format('N') - 1) . ' days');
        $weekDays = [];
        $weekDayNames = ['Lun.', 'Mar.', 'Mer.', 'Jeu.', 'Ven.', 'Sam.', 'Dim.'];
        foreach ($weekDayNames as $index => $name) {
            $day = $monday->modify('+' . $index . ' days');
            $weekDays[] = [
                'date' => $day->format('Y-m-d'),
                'label' => self::dateLabel($day),
                'short' => $name . ' ' . $day->format('j'),
            ];
        }
        $weeks = [];
        for ($first = $selected->modify('first day of this month'); $first->format('m') === $selected->format('m'); ) {
            $weekStart = $first->modify('-' . ((int) $first->format('N') - 1) . ' days');
            $weeks[] = [
                'date' => $first->format('Y-m-d'),
                'label' => $weekStart->format('d') . ' – ' . $weekStart->modify('+6 days')->format('d/m'),
                'active' => $weekStart->format('Y-m-d') === $monday->format('Y-m-d'),
            ];
            $first = $weekStart->modify('+7 days');
        }

        return $this->view->render($request, 'calendar/index', [
            'date' => $date,
            'currentPresence' => $currentPresence,
            'currentSignals' => $currentPresence,
            'ownSignal' => $currentPresence[$id] ?? null,
            'presenceServerTime' => time(),
            'day' => $this->selectedDay($selected, $id, $now),
            'weeks' => $weeks,
            'weekDays' => $weekDays,
            'previousDate' => $selected->modify('-7 days')->format('Y-m-d'),
            'nextDate' => $selected->modify('+7 days')->format('Y-m-d'),
            'today' => $now->format('Y-m-d'),
            'defaultDeparture' => $this->rides->isUpcoming($date, '07:15', $now) ? '07:15' : '',
            'defaultReturn' => $this->rides->isUpcoming($date, '17:15', $now) ? '17:15' : '',
        ]);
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
            foreach ($teacher['blocks'] as &$block) {
                $block['track_left'] = $percentage($block['start_minute'] - $axisFirst);
                $block['track_width'] = $percentage($block['end_minute'] - $block['start_minute']);
            }
            unset($block);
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

        return [
            'date' => $date,
            'label' => self::dateLabel($selected),
            'teachers' => $teachers,
            'own' => $teachers[$id] ?? null,
            'offers' => $offers,
            'proposalDirections' =>
                $own && $this->rides->isUpcoming($date, '23:59', $now)
                    ? array_diff(['aller', 'retour'], $this->rides->engagedDirections($id, $date))
                    : [],
            'axisFirst' => self::axisLabel($axisFirst),
            'axisMiddle' => self::axisLabel(intdiv($axisFirst + $axisLast, 2)),
            'axisLast' => self::axisLabel($axisLast),
        ];
    }

    private static function axisLabel(int $minutes): string
    {
        return sprintf('%d h', intdiv($minutes, 60)) . ($minutes % 60 === 0 ? '' : sprintf(' %02d', $minutes % 60));
    }

    private static function dateLabel(DateTimeImmutable $day): string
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

        return $names[(int) $day->format('w')] . ' ' . $day->format('j') . ' ' . $months[(int) $day->format('n')];
    }

    #[Route('/trajets', name: 'unishare_trips', methods: ['GET'])]
    public function mine(Request $request): Response
    {
        $now = $this->rides->now();
        $userId = $this->user()->getId();
        $active = $history = [];
        foreach ($this->rides->myRides($userId) as $ride) {
            if (
                $ride['statut'] === 'ouvert' &&
                ($ride['conducteur_id'] == $userId || $ride['reservation_status'] === 'active') &&
                $this->rides->isUpcoming($ride['date_locale'], $ride['heure_depart'], $now)
            ) {
                $active[] = $ride;
            } else {
                $history[] = $ride;
            }
        }

        return $this->view->render($request, 'trips/index', compact('active', 'history'));
    }

    #[Route('/trajets/proposer', name: 'unishare_trip_propose', methods: ['POST'])]
    public function propose(Request $request): Response
    {
        $this->checkCsrf($request, 'trip_propose');
        $date = $request->request->getString('date');
        try {
            $direction = $request->request->getString('direction');
            $time = $request->request->getString('departure');
            if ($direction === 'aller_retour') {
                $this->rides->proposeRoundTrip(
                    $this->user()->getId(),
                    $date,
                    $time,
                    $request->request->getString('return_time'),
                    $request->request->getInt('capacity'),
                );
            } else {
                $this->rides->propose(
                    $this->user()->getId(),
                    $date,
                    $direction,
                    $time,
                    $request->request->getInt('capacity'),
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
        }

        return new RedirectResponse(
            $this->urls->generate('unishare_calendar', ['date' => $date]),
            Response::HTTP_SEE_OTHER,
        );
    }

    #[Route(
        '/trajets/{id}/{action}',
        name: 'unishare_trip_action',
        requirements: ['id' => '[1-9][0-9]{0,9}', 'action' => 'rejoindre|quitter|annuler'],
        methods: ['POST'],
    )]
    public function action(Request $request, int $id, string $action): Response
    {
        $this->checkCsrf($request, 'trip_' . $action . '_' . $id);
        try {
            $userId = $this->user()->getId();
            $changed =
                $action === 'annuler'
                    ? $this->rides->cancel($userId, $id)
                    : $this->rides->changeReservation($userId, $id, $action === 'rejoindre');
            $request
                ->getSession()
                ->getFlashBag()
                ->add(
                    'ride_success',
                    $changed ? 'Votre trajet a été mis à jour.' : 'Le trajet est déjà dans cet état.',
                );
        } catch (\DomainException $exception) {
            $request->getSession()->getFlashBag()->add('ride_error', $exception->getMessage());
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

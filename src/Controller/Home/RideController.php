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
        $selected = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Europe/Paris'));
        if (!$selected || $selected->format('Y-m-d') !== $date) {
            $selected = new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'));
        }
        $date = $selected->format('Y-m-d');
        $id = $this->user()->getId();
        $currentPresence = $this->iutPresence->current();
        $today = (new DateTimeImmutable('today', new DateTimeZone('Europe/Paris')))->format('Y-m-d');
        $todayAde = $this->rides->presence($today, $id);
        $withoutAde = array_diff_key($currentPresence, $todayAde);
        $monday = $selected->modify('-' . ((int) $selected->format('N') - 1) . ' days');
        $sunday = $monday->modify('+6 days');
        $days = [];
        for ($index = 0; $index < 7; ++$index) {
            $day = $monday->modify('+' . $index . ' days');
            $dayKey = $day->format('Y-m-d');
            $teachers = $this->rides->presence($dayKey, $id);
            $firstMinute = $teachers ? min(array_column($teachers, 'first')) : 420;
            $lastMinute = $teachers ? max(array_column($teachers, 'last')) : 1200;
            $axisFirst = (int) floor($firstMinute / 60) * 60;
            $axisLast = max($axisFirst + 60, (int) ceil($lastMinute / 60) * 60);
            $span = $axisLast - $axisFirst;
            $own = $teachers[$id] ?? null;
            foreach ($teachers as &$teacher) {
                foreach ($teacher['blocks'] as &$block) {
                    $startMinute = (float) $block['left'] * 14.4;
                    $widthMinute = (float) $block['width'] * 14.4;
                    $block['track_left'] = round((($startMinute - $axisFirst) * 100) / $span, 3);
                    $block['track_width'] = round(($widthMinute * 100) / $span, 3);
                }
                unset($block);
                $teacher['first_label'] = sprintf('%02d h %02d', intdiv($teacher['first'], 60), $teacher['first'] % 60);
                $teacher['last_label'] = sprintf('%02d h %02d', intdiv($teacher['last'], 60), $teacher['last'] % 60);
                $teacher['track_left'] = (($teacher['first'] - $axisFirst) * 100) / $span;
                $teacher['track_width'] = (($teacher['last'] - $teacher['first']) * 100) / $span;
                $teacher['delays'] = [];
                if ($own && $teacher['id'] !== $id) {
                    foreach (['first', 'last'] as $edge) {
                        $left = min($own[$edge], $teacher[$edge]);
                        $width = abs($own[$edge] - $teacher[$edge]);
                        if ($width > 0) {
                            $teacher['delays'][] = [
                                'left' => (($left - $axisFirst) * 100) / $span,
                                'width' => ($width * 100) / $span,
                            ];
                        }
                    }
                }
            }
            unset($teacher);
            $offers = $this->rides->offers($dayKey, $id, $teachers);
            foreach ($offers as $offer) {
                $driverId = (int) $offer['conducteur_id'];
                if (isset($teachers[$driverId]) && $offer['booked']) {
                    $teachers[$driverId]['joined_directions'][] = $offer['sens'];
                }
                if (isset($teachers[$driverId]) && $offer['recommended']) {
                    $teachers[$driverId]['recommended_directions'][] = $offer['sens'];
                }
            }
            $days[] = [
                'date' => $dayKey,
                'label' => self::dateLabel($day),
                'weekday' => (int) $day->format('w'),
                'teachers' => $teachers,
                'own' => $teachers[$id] ?? null,
                'offers' => $offers,
                'axisFirst' => self::axisLabel($axisFirst),
                'axisMiddle' => self::axisLabel(intdiv($axisFirst + $axisLast, 2)),
                'axisLast' => self::axisLabel($axisLast),
            ];
        }

        $weeks = [];
        for ($first = $selected->modify('first day of this month'); $first->format('m') === $selected->format('m'); ) {
            $weekStart = $first->modify('-' . ((int) $first->format('N') - 1) . ' days');
            $weeks[] = [
                'date' => $weekStart->format('Y-m-d'),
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
            'withoutAde' => $withoutAde,
            'presenceServerTime' => time(),
            'days' => $days,
            'weeks' => $weeks,
            'weekLabel' => self::dateLabel($monday, false) . ' – ' . self::dateLabel($sunday, false),
            'previousDate' => $monday->modify('-7 days')->format('Y-m-d'),
            'nextDate' => $monday->modify('+7 days')->format('Y-m-d'),
            'today' => $today,
            'now' => (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format('Y-m-d H:i:s'),
        ]);
    }

    private static function axisLabel(int $minutes): string
    {
        return sprintf('%d h', intdiv($minutes, 60)) . ($minutes % 60 === 0 ? '' : sprintf(' %02d', $minutes % 60));
    }

    private static function dateLabel(DateTimeImmutable $day, bool $weekday = true): string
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

        return ($weekday ? $names[(int) $day->format('w')] . ' ' : '') .
            $day->format('j') .
            ' ' .
            $months[(int) $day->format('n')] .
            ($weekday ? '' : ' ' . $day->format('Y'));
    }

    #[Route('/trajets', name: 'unishare_trips', methods: ['GET'])]
    public function mine(Request $request): Response
    {
        $now = (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))->format('Y-m-d H:i:s');
        $active = $history = [];
        foreach ($this->rides->myRides($this->user()->getId()) as $ride) {
            if (
                $ride['statut'] === 'ouvert' &&
                ($ride['conducteur_id'] == $this->user()->getId() || $ride['reservation_status'] === 'active') &&
                $ride['date_locale'] . ' ' . $ride['heure_depart'] >= $now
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

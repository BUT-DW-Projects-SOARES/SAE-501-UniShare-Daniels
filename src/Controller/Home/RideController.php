<?php

namespace App\Controller\Home;

use App\Security\User;
use App\Service\Common\PageView;
use App\Service\Covoiturage\RideCalendar;
use App\Service\Covoiturage\RideHistory;
use App\Service\Covoiturage\RideRules;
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
        private readonly RideCalendar $calendar,
        private readonly PageView $view,
        private readonly Security $security,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    #[Route('/calendrier', name: 'unishare_calendar', methods: ['GET'])]
    public function calendar(Request $request): Response
    {
        $mode = $request->query->getString('vue', 'semaine');
        $calendar = $this->calendar->build(
            $this->user()->getId(),
            $request->query->getString('date'),
            $mode,
            $mode === 'personnalise' ? $request->query->getString('du') : '',
            $mode === 'personnalise' ? $request->query->getString('au') : '',
        );

        return $this->view->render($request, 'calendar/index', $calendar);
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
            $ride['date_label'] = RideCalendar::dateLabel($date, false) . ' ' . $date->format('Y');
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
            $this->urls->generate('unishare_calendar', RideRules::parseDate($date) ? ['date' => $date] : []),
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

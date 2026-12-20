<?php

namespace App\Controller\Admin;

use App\Service\Admin\AdminOperationException;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin')]
final class AdminTripController extends AbstractAdminController
{
    #[Route('/trajets', name: 'unishare_admin_trips', methods: ['GET'])]
    public function trips(Request $request): Response
    {
        $date = $request->query->getString('date');
        $parsed =
            preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $date) === 1
                ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date)
                : false;
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            $date = '';
        }
        $direction = $request->query->getString('sens');
        $status = $request->query->getString('statut');
        if (!in_array($direction, ['aller', 'retour'], true)) {
            $direction = '';
        }
        if (!in_array($status, ['ouvert', 'annule'], true)) {
            $status = '';
        }

        return $this->render($request, 'trips', [
            'date' => $date,
            'direction' => $direction,
            'status' => $status,
            'listing' => $this->data->trips($date, $direction, $status, $this->page($request)),
        ]);
    }

    #[Route('/trajets/nettoyer', name: 'unishare_admin_trips_clean', methods: ['POST'])]
    public function cleanTripHistory(Request $request): Response
    {
        $this->checkToken($request, 'admin_trips_clean');
        $this->data->cleanTripHistory();
        $this->flash($request, 'success', 'Les anciens trajets ont été masqués pour tous les comptes.');

        return $this->redirect('unishare_admin_trips');
    }

    #[Route('/trajets/tout-supprimer', name: 'unishare_admin_trips_delete_all', methods: ['POST'])]
    public function deleteAllTrips(Request $request): Response
    {
        if (!$this->confirmedDeletion($request, 'admin_trips_delete_all')) {
            return $this->redirect('unishare_admin_trips');
        }

        try {
            $count = $this->data->deleteAllTrips();
            $message = match ($count) {
                0 => 'Aucun trajet à supprimer.',
                1 => 'Le trajet et ses réservations ont été supprimés.',
                default => sprintf('%d trajets et leurs réservations ont été supprimés.', $count),
            };
            $this->flash($request, 'success', $message);
        } catch (RetryableException) {
            $this->flash($request, 'error', 'Les trajets sont momentanément occupés. Réessayez.');
        }

        return $this->redirect('unishare_admin_trips');
    }

    #[Route('/trajets/{id}', name: 'unishare_admin_trip', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET'])]
    public function crew(Request $request, int $id): Response
    {
        $crew = $this->data->crew($id);
        if ($crew === null) {
            throw new NotFoundHttpException('Ce trajet est introuvable.');
        }

        return $this->render($request, 'trip', $crew);
    }

    #[Route(
        '/trajets/{id}/annuler',
        name: 'unishare_admin_trip_cancel',
        requirements: ['id' => '[1-9][0-9]{0,9}'],
        methods: ['POST'],
    )]
    public function cancelTrip(Request $request, int $id): Response
    {
        $this->checkToken($request, 'admin_trip_cancel_' . $id);
        try {
            $changed = $this->data->cancelTrip($id);
            $this->flash(
                $request,
                'success',
                $changed
                    ? 'Trajet annulé. Les participants ont reçu une notification UniShare.'
                    : 'Le trajet est déjà annulé.',
            );

            return $this->redirect('unishare_admin_trip', ['id' => $id]);
        } catch (AdminOperationException $exception) {
            $this->flash($request, 'error', $exception->getMessage());

            return $this->redirect('unishare_admin_trips');
        }
    }

    #[Route(
        '/trajets/{id}/modifier',
        name: 'unishare_admin_trip_edit',
        requirements: ['id' => '[1-9][0-9]{0,9}'],
        methods: ['POST'],
    )]
    public function editTrip(Request $request, int $id): Response
    {
        $this->checkToken($request, 'admin_trip_edit_' . $id);
        try {
            $changed = $this->data->editTrip(
                $id,
                $request->request->getString('date'),
                $request->request->getString('sens'),
                $request->request->getString('heure'),
                $request->request->getInt('capacite'),
            );
            $this->flash($request, 'success', $changed ? 'Le trajet a été modifié.' : 'Aucune modification du trajet.');
        } catch (AdminOperationException $exception) {
            $this->flash($request, 'error', $exception->getMessage());
        }

        return $this->redirect('unishare_admin_trip', ['id' => $id]);
    }

    #[Route(
        '/trajets/{id}/supprimer',
        name: 'unishare_admin_trip_delete',
        requirements: ['id' => '[1-9][0-9]{0,9}'],
        methods: ['POST'],
    )]
    public function deleteTrip(Request $request, int $id): Response
    {
        $this->checkToken($request, 'admin_trip_delete_' . $id);
        try {
            $this->data->deleteTrip($id);
            $this->flash($request, 'success', 'Le trajet annulé et ses réservations ont été supprimés.');
        } catch (AdminOperationException $exception) {
            $this->flash($request, 'error', $exception->getMessage());
        }

        return $this->redirect('unishare_admin_trips');
    }
}

<?php

namespace App\Controller\Admin;

use App\Security\User;
use App\Service\Admin\AdminOperationException;
use App\Service\Security\PasswordReset;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin')]
final class AdminUserController extends AbstractAdminController
{
    #[Route('/utilisateurs', name: 'unishare_admin_users', methods: ['GET'])]
    public function users(Request $request): Response
    {
        $query = mb_substr(trim($request->query->getString('q')), 0, 160);
        $status = $request->query->getString('statut');

        $demoSection = $request->query->getString('section') === 'demo';

        return $this->render($request, 'users', [
            'query' => $query,
            'status' => $status,
            'demoSection' => $demoSection,
            'listing' => $this->data->users($query, $status, $this->page($request), $demoSection),
        ]);
    }

    #[Route(
        '/utilisateurs/{id}/calendrier',
        name: 'unishare_admin_user_calendar',
        requirements: ['id' => '[1-9][0-9]{0,9}'],
        methods: ['GET'],
    )]
    public function userCalendar(Request $request, int $id): Response
    {
        $calendar = $this->data->userCalendar($id, $this->page($request));
        if ($calendar === null) {
            throw new NotFoundHttpException();
        }

        return $this->render($request, 'user_calendar', $calendar);
    }

    #[Route(
        '/utilisateurs/{id}/{action}',
        name: 'unishare_admin_user_action',
        requirements: [
            'id' => '[1-9][0-9]{0,9}',
            'action' => 'approuver|suspendre|reactiver|promouvoir|retrograder|anonymiser',
        ],
        methods: ['POST'],
    )]
    public function changeUser(Request $request, int $id, string $action): Response
    {
        $this->checkToken($request, 'admin_user_' . $action . '_' . $id);
        $actor = $this->security->getUser();
        if (!($actor instanceof User)) {
            throw new AccessDeniedHttpException();
        }

        try {
            $changed = $this->data->changeUser($actor->getId(), $id, $action);
            $this->flash($request, 'success', $changed ? 'Compte mis à jour.' : 'Le compte est déjà dans cet état.');
        } catch (AdminOperationException $exception) {
            $this->flash($request, 'error', $exception->getMessage());
        } catch (RetryableException) {
            $this->flash($request, 'error', 'Le compte est occupé. Réessayez dans un instant.');
        }

        return $this->redirect('unishare_admin_users');
    }

    #[Route(
        '/utilisateurs/{id}/reinitialiser',
        name: 'unishare_admin_user_reset',
        requirements: ['id' => '[1-9][0-9]{0,9}'],
        methods: ['POST'],
    )]
    public function resetUserPassword(Request $request, int $id, PasswordReset $reset): Response
    {
        $this->checkToken($request, 'admin_user_reset_' . $id);
        try {
            if ($reset->requestForUser($id)) {
                $this->flash($request, 'success', 'Le lien de réinitialisation a été envoyé.');
            } else {
                $this->flash(
                    $request,
                    'error',
                    'Envoi impossible. Vérifiez le compte, le transport e-mail ou réessayez dans une minute.',
                );
            }
        } catch (RetryableException) {
            $this->flash($request, 'error', 'Le compte est occupé. Vérifiez l’envoi avant de réessayer.');
        }

        return $this->redirect('unishare_admin_users');
    }
}

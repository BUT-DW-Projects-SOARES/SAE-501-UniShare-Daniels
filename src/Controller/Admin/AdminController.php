<?php

namespace App\Controller\Admin;

use App\Security\User;
use App\Command\SeedDemoCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use App\Service\Admin\AdminData;
use App\Service\Admin\AdminOperationException;
use App\Service\Admin\AdminSettings;
use App\Service\Ade\AdeProjectApi;
use App\Service\Common\PageView;
use App\Service\Notification\UniShareMailer;
use App\Service\Security\PasswordReset;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** Les mutations administratives exigent le rôle admin et un jeton CSRF propre à chaque action. */
#[Route('/admin')]
final class AdminController
{
    public function __construct(
        private readonly PageView $view,
        private readonly AdminData $data,
        private readonly UrlGeneratorInterface $urls,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly Security $security,
    ) {}

    #[Route('', name: 'unishare_admin', methods: ['GET'])]
    public function dashboard(Request $request, UniShareMailer $mail): Response
    {
        return $this->render($request, 'index', [
            'counts' => $this->data->dashboard(),
            'mailTransport' => $mail->transport(),
        ]);
    }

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
            $this->data->editTrip(
                $id,
                $request->request->getString('date'),
                $request->request->getString('sens'),
                $request->request->getString('heure'),
                $request->request->getInt('capacite'),
            );
            $this->flash($request, 'success', 'Le trajet a été modifié et ses participants ont été avertis.');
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

    #[Route('/notifications/nettoyer', name: 'unishare_admin_notifications_clean', methods: ['POST'])]
    public function cleanNotifications(Request $request): Response
    {
        if (!$this->confirmedDeletion($request, 'admin_notifications_clean')) {
            return $this->redirect('unishare_admin_notifications');
        }
        $count = $this->data->cleanNotifications();
        $this->flash($request, 'success', sprintf('%d notifications supprimées.', $count));

        return $this->redirect('unishare_admin_notifications');
    }

    #[Route('/notifications', name: 'unishare_admin_notifications', methods: ['GET'])]
    public function notifications(Request $request): Response
    {
        $types = $this->data->notificationTypes();
        $type = $request->query->getString('type');
        if (!in_array($type, $types, true)) {
            $type = '';
        }
        $status = $request->query->getString('statut');

        return $this->render($request, 'notifications', [
            'types' => $types,
            'type' => $type,
            'status' => $status,
            'listing' => $this->data->notifications($type, $status, $this->page($request)),
        ]);
    }

    #[Route('/configuration', name: 'unishare_admin_config', methods: ['GET'])]
    public function config(
        Request $request,
        UniShareMailer $mail,
        AdminSettings $settings,
        SeedDemoCommand $demo,
        AdeProjectApi $ade,
    ): Response {
        return $this->render($request, 'config', [
            'adeProjectApiConfigured' => $ade->isConfigured(),
            'adeRoomAliases' => $settings->text(AdminSettings::ADE_ROOM_ALIASES),
            'mailFrom' => $mail->sender(),
            'mailTransport' => $mail->transport(),
            'settings' => $settings->values(),
            'examplesAvailable' => $demo->isAvailable(),
            'examplesEnabled' => $demo->isAvailable() && $this->data->examplesEnabled(),
        ]);
    }

    #[Route('/configuration/exemples', name: 'unishare_admin_examples', methods: ['POST'])]
    public function examples(Request $request, SeedDemoCommand $demo): Response
    {
        if (!$demo->isAvailable()) {
            throw new NotFoundHttpException();
        }
        $this->checkToken($request, 'admin_examples');
        $action = $request->request->getString('action');
        if (!in_array($action, ['enable', 'disable'], true)) {
            throw new BadRequestHttpException('Action inconnue.');
        }
        $enable = $action === 'enable';
        $options = ['--toggle-accounts' => true] + ($enable ? [] : ['--clear' => true]);
        $result = $demo->run(new ArrayInput($options), new BufferedOutput());
        $this->flash(
            $request,
            $result === 0 ? 'success' : 'error',
            $result === 0
                ? ($enable
                    ? 'Les exemples sont activés.'
                    : 'Les exemples ont été supprimés.')
                : 'Impossible de modifier les exemples.',
        );

        return $this->redirect('unishare_admin_config');
    }

    #[Route(
        '/configuration/reglages/{section}',
        name: 'unishare_admin_settings_save',
        requirements: ['section' => 'general|security|mail|appearance'],
        methods: ['POST'],
    )]
    public function saveSettings(Request $request, string $section, AdminSettings $settings): Response
    {
        $this->checkToken($request, 'admin_settings_' . $section);
        $keys = match ($section) {
            'general' => ['platform_name'],
            'security' => [
                'password_min_length',
                'default_register_role',
                'validation_delai_jours',
                'validation_renvoi_cooldown',
            ],
            'mail' => [
                'mail_from',
                'mail_host',
                'mail_port',
                'mail_user',
                'mail_password',
                'mail_accueil',
                'mail_signature',
            ],
            'appearance' => ['mail_couleur', 'mail_logo'],
        };
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $request->request->getString($key);
        }
        if ($section === 'appearance' && $request->request->getString('action') === 'reset') {
            $values = ['mail_couleur' => '#22398E', 'mail_logo' => ''];
        }
        try {
            $settings->save($values);
            $this->flash($request, 'success', 'Les réglages ont été enregistrés.');
        } catch (AdminOperationException $exception) {
            $this->flash($request, 'error', $exception->getMessage());
        }

        return $this->redirect('unishare_admin_config');
    }

    #[Route('/configuration/email', name: 'unishare_admin_mail_save', methods: ['POST'])]
    public function saveMail(Request $request, UniShareMailer $mail): Response
    {
        $this->checkToken($request, 'admin_mail');
        try {
            $mail->changeSender(trim($request->request->getString('mail_from')));
            $this->flash($request, 'success', 'Expéditeur enregistré.');
        } catch (AdminOperationException $exception) {
            $this->flash($request, 'error', $exception->getMessage());
        }

        return $this->redirect('unishare_admin_config');
    }

    #[Route('/configuration/email/test', name: 'unishare_admin_mail_test', methods: ['POST'])]
    public function testMail(Request $request, UniShareMailer $mail): Response
    {
        $this->checkToken($request, 'admin_mail_test');
        $actor = $this->security->getUser();
        if (!($actor instanceof User)) {
            throw new AccessDeniedHttpException();
        }
        if (User::isDemoAddress(mb_strtolower(trim($actor->getUserIdentifier())))) {
            $this->flash($request, 'error', 'Cette adresse de démonstration ne reçoit pas de courriels de test.');
        } elseif ($mail->transport() === 'null') {
            $this->flash($request, 'error', 'Le transport e-mail est désactivé dans cet environnement.');
        } elseif (
            $mail->send(
                $actor->getUserIdentifier(),
                'Test e-mail UniShare',
                'Le SMTP UniShare a pris en charge ce message.',
            )
        ) {
            $this->flash($request, 'success', 'Le courriel de test a été remis au transport.');
        } else {
            $this->flash($request, 'error', 'Le courriel de test a échoué. Vérifiez la configuration SMTP.');
        }

        return $this->redirect('unishare_admin_config');
    }

    #[Route('/configuration/salles-ade', name: 'unishare_admin_ade_rooms_save', methods: ['POST'])]
    public function saveAdeRooms(Request $request, AdminSettings $settings): Response
    {
        $this->checkToken($request, 'admin_ade_rooms');
        if (!$request->request->has('ade_room_aliases')) {
            throw new BadRequestHttpException('La liste des codes de salles ADE est manquante.');
        }
        try {
            $settings->changeAdeRoomAliases($request->request->getString('ade_room_aliases'));
            $this->flash($request, 'success', 'Codes de salles ADE enregistrés.');
        } catch (AdminOperationException $exception) {
            $this->flash($request, 'error', $exception->getMessage());
        }

        return $this->redirect('unishare_admin_config');
    }

    private function render(Request $request, string $template, array $context): Response
    {
        $response = $this->view->render($request, 'admin/' . $template, $context);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    private function checkToken(Request $request, string $id): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken($id, $request->request->getString('_csrf_token')))) {
            throw new AccessDeniedHttpException('Le jeton de sécurité est invalide.');
        }
    }

    private function confirmedDeletion(Request $request, string $intent): bool
    {
        $this->checkToken($request, $intent);
        if (trim($request->request->getString('confirmation')) === 'SUPPRIMER') {
            return true;
        }

        $this->flash($request, 'error', 'Saisissez SUPPRIMER pour confirmer la suppression.');

        return false;
    }

    private function page(Request $request): int
    {
        return max(1, min(100000, $request->query->getInt('page', 1)));
    }

    private function flash(Request $request, string $type, string $message): void
    {
        $request
            ->getSession()
            ->getFlashBag()
            ->add('admin_' . $type, $message);
    }

    private function redirect(string $route, array $parameters = []): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate($route, $parameters), Response::HTTP_SEE_OTHER);
    }
}

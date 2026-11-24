<?php

namespace App\Controller\Home;

use App\Security\User;
use App\Service\Ade\CalendarImport;
use App\Service\Common\PageView;
use App\Service\Security\AccountProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** Les modifications de profil restent liées au titulaire authentifié du compte. */
#[Route('/compte')]
final class AccountController
{
    public function __construct(
        private readonly PageView $view,
        private readonly \App\Service\Notification\PushConfiguration $push,
        private readonly AccountProfile $profile,
        private readonly CalendarImport $calendar,
        private readonly Connection $database,
        private readonly Security $security,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    #[Route('', name: 'unishare_account', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $id = $this->user()->getId();
        $profile = $this->profile->information($id);
        $response = $this->view->render($request, 'account/index', [
            'profile' => $profile,
            'pushPublicKey' => $this->push->publicKey(),
            'passwordMinimum' => $this->profile->minimumPasswordLength(),
            'calendarResource' => $this->calendar->resourceNumber($id, $profile['ade_identifiant']),
            'calendarStatus' =>
                $this->database->fetchAssociative(
                    'SELECT statut_sync, derniere_reussite_le, derniere_tentative_le FROM calendrier_ade WHERE utilisateur_id = ?',
                    [$id],
                ) ?:
                null,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    #[Route(
        '/modifier/{action}',
        name: 'unishare_account_update',
        requirements: ['action' => 'profil|mot-de-passe|email|photo|supprimer-photo|calendrier|supprimer-calendrier'],
        methods: ['POST'],
    )]
    public function update(Request $request, string $action): Response
    {
        $this->checkCsrf($request, 'account_' . $action);
        $id = $this->user()->getId();
        try {
            switch ($action) {
                case 'profil':
                    $this->profile->changeIdentity(
                        $id,
                        trim($request->request->getString('first_name')),
                        trim($request->request->getString('last_name')),
                        $request->request->has('ade_identifier')
                            ? trim($request->request->getString('ade_identifier'))
                            : null,
                    );
                    $message = 'Votre profil a été enregistré.';
                    break;
                case 'mot-de-passe':
                    $password = $request->request->getString('password');
                    if ($password !== $request->request->getString('password_confirmation')) {
                        throw new \DomainException('Les mots de passe doivent être identiques.');
                    }
                    $this->profile->changePassword($id, $request->request->getString('current_password'), $password);
                    $request->getSession()->invalidate();

                    return new RedirectResponse($this->urls->generate('unishare_login'), Response::HTTP_SEE_OTHER);
                case 'email':
                    $this->profile->requestEmail(
                        $id,
                        $request->request->getString('current_password'),
                        mb_strtolower(trim($request->request->getString('email'))),
                    );
                    $message = 'Un lien de confirmation a été envoyé à votre nouvelle adresse.';
                    break;
                case 'photo':
                    $file = $request->files->get('avatar');
                    if (!($file instanceof UploadedFile)) {
                        throw new \DomainException('Choisissez une photo à envoyer.');
                    }
                    $this->profile->changeAvatar($id, $file);
                    $message = 'Votre photo de profil a été enregistrée.';
                    break;
                case 'supprimer-photo':
                    $this->profile->changeAvatar($id, null);
                    $message = 'Votre photo de profil a été supprimée.';
                    break;
                case 'supprimer-calendrier':
                    $this->calendar->remove($id);
                    $message = 'Votre planning et son lien ADE ont été supprimés.';
                    break;
                case 'calendrier':
                    $count = $request->request->has('calendar_resource')
                        ? $this->calendar->syncResource($id, trim($request->request->getString('calendar_resource')))
                        : $this->calendar->sync($id, trim($request->request->getString('calendar_url')));
                    if ($count === 0) {
                        $request
                            ->getSession()
                            ->getFlashBag()
                            ->add(
                                'account_error',
                                'Le fichier ADE a été lu, mais aucun cours à Haguenau n’a été identifié dans la période importée. Vérifiez les dates et les salles de l’export dans ADE.',
                            );

                        return new RedirectResponse(
                            $this->urls->generate('unishare_account'),
                            Response::HTTP_SEE_OTHER,
                        );
                    }
                    $message = sprintf(
                        'Votre calendrier a été synchronisé. %d créneaux à Haguenau ont été importés.',
                        $count,
                    );
                    break;
            }
            $request->getSession()->getFlashBag()->add('account_success', $message);
        } catch (RetryableException) {
            $request->getSession()->getFlashBag()->add('account_error', 'Le compte est occupé. Réessayez.');
        } catch (\DomainException $error) {
            $request->getSession()->getFlashBag()->add('account_error', $error->getMessage());
        }

        return new RedirectResponse($this->urls->generate('unishare_account'), Response::HTTP_SEE_OTHER);
    }

    #[Route(
        '/confirmer-email/{token}',
        name: 'unishare_account_email',
        requirements: ['token' => '[a-f0-9]{64}'],
        methods: ['GET', 'POST'],
    )]
    public function confirmEmail(Request $request, string $token): Response
    {
        $error = false;
        if ($request->isMethod('POST')) {
            $this->checkCsrf($request, 'account_email_' . $token);
            try {
                if ($this->profile->confirmEmail($this->user()->getId(), $token)) {
                    $request->getSession()->invalidate();

                    return new RedirectResponse($this->urls->generate('unishare_login'), Response::HTTP_SEE_OTHER);
                }
                $error = true;
            } catch (RetryableException) {
                $request->getSession()->getFlashBag()->add('account_error', 'Le compte est occupé. Réessayez.');
            } catch (\DomainException $exception) {
                $request->getSession()->getFlashBag()->add('account_error', $exception->getMessage());
            }
        }

        $response = $this->view->render($request, 'account/confirm_email', compact('token', 'error'));
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    #[Route(
        '/photo/{id}',
        name: 'unishare_account_avatar',
        requirements: ['id' => '[1-9][0-9]{0,9}'],
        methods: ['GET'],
    )]
    public function avatar(int $id): Response
    {
        $this->user();
        $avatar = $this->profile->avatar($id);
        if ($avatar === null) {
            throw new NotFoundHttpException();
        }
        $bytes = is_resource($avatar['avatar']) ? stream_get_contents($avatar['avatar']) : $avatar['avatar'];
        $response = new Response($bytes, Response::HTTP_OK, [
            'Content-Type' => $avatar['avatar_mime'],
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'",
        ]);

        return $response;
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

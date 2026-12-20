<?php

namespace App\Controller\Home;

use App\Security\User;
use App\Service\Common\PageView;
use App\Service\Notification\NotificationService;
use Doctrine\DBAL\Exception\RetryableException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** Les actions de lecture et de retrait restent limitées aux notifications du compte connecté. */
#[Route('/notifications')]
final class NotificationController
{
    public function __construct(
        private readonly PageView $view,
        private readonly NotificationService $notifications,
        private readonly Security $security,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    #[Route('', name: 'unishare_notifications', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $id = $request->query->getInt('message');
        $listing = $this->notifications->pageForUser($this->userId(), $request->query->all()['page'] ?? 1);
        $response = $this->view->render($request, 'notifications/index', [
            'listing' => $listing,
            'notifications' => $listing['rows'],
            'pushDetail' => $id > 0 ? $this->notifications->pushDetail($this->userId(), $id) : null,
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    #[Route('/preferences', name: 'unishare_notifications_preferences', methods: ['POST'])]
    public function preferences(Request $request): Response
    {
        $this->checkToken($request, 'notification-preferences');
        $disableAll = $request->request->getString('action') === 'disable_all';
        try {
            $this->notifications->savePreferences(
                $this->userId(),
                $request->request->getBoolean('notifications_site'),
                $request->request->getBoolean('notifications_email'),
                $disableAll,
            );
            $request
                ->getSession()
                ->getFlashBag()
                ->add(
                    'account_success',
                    $disableAll
                        ? 'Toutes les notifications de covoiturage sont désactivées.'
                        : 'Vos préférences de notification ont été enregistrées.',
                );
        } catch (RetryableException) {
            $request->getSession()->getFlashBag()->add('account_error', 'Le compte est occupé. Réessayez.');
        } catch (\DomainException $error) {
            $request->getSession()->getFlashBag()->add('account_error', $error->getMessage());
        }
        if ($request->request->getString('return_to') === 'account') {
            return new RedirectResponse($this->urls->generate('unishare_account'), Response::HTTP_SEE_OTHER);
        }
        return $this->redirectToList();
    }

    #[Route('/{id<[1-9][0-9]{0,9}>}/lue', name: 'unishare_notification_read', methods: ['POST'])]
    public function read(Request $request, int $id): Response
    {
        $this->checkToken($request, 'notification-read-' . $id);
        $changed = $this->notifications->markRead($this->userId(), $id);
        $request
            ->getSession()
            ->getFlashBag()
            ->add(
                $changed ? 'notification_success' : 'info',
                $changed ? 'Notification marquée comme lue.' : 'Cette notification est déjà lue ou indisponible.',
            );

        return $this->redirectToList();
    }

    #[Route('/tout-lire', name: 'unishare_notifications_read_all', methods: ['POST'])]
    public function readAll(Request $request): Response
    {
        $this->checkToken($request, 'notification-read-all');
        $this->notifications->markAllRead($this->userId());
        $request
            ->getSession()
            ->getFlashBag()
            ->add('notification_success', 'Toutes vos notifications sont marquées comme lues.');

        return $this->redirectToList();
    }

    #[Route('/vider', name: 'unishare_notifications_clear', methods: ['POST'])]
    public function clear(Request $request): Response
    {
        $this->checkToken($request, 'notification-clear');
        $this->notifications->clearHistory($this->userId());
        $request
            ->getSession()
            ->getFlashBag()
            ->add('notification_success', 'Votre historique de notifications a été vidé.');

        return $this->redirectToList();
    }

    private function userId(): int
    {
        $user = $this->security->getUser();
        if (!($user instanceof User)) {
            throw new AccessDeniedHttpException();
        }

        return $user->getId();
    }

    private function checkToken(Request $request, string $id): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken($id, $request->request->getString('_csrf_token')))) {
            throw new AccessDeniedHttpException('Le formulaire a expiré. Rechargez la page.');
        }
    }

    private function redirectToList(): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate('unishare_notifications'), Response::HTTP_SEE_OTHER);
    }
}

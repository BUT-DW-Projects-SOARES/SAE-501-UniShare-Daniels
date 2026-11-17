<?php

namespace App\Controller\Security;

use App\Service\Common\PageView;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class SecurityController
{
    public function __construct(private readonly PageView $view, private readonly UrlGeneratorInterface $urls)
    {
    }

    #[Route('/connexion', name: 'unishare_login', methods: ['GET', 'POST'])]
    public function login(Request $request): Response
    {
        if (!$request->isMethod('POST')) {
            return $this->view->render($request, 'security/login');
        }

        $this->checkToken($request);
        $session = $request->getSession();
        $nextRoute = $session->remove('demo_next_route') ?? 'unishare_calendar';
        $session->migrate(true);
        $session->remove('demo_token');
        $session->set('demo_signed_in', true);

        return $this->redirect($nextRoute, Response::HTTP_SEE_OTHER);
    }

    #[Route('/deconnexion', name: 'unishare_logout', methods: ['POST'])]
    public function logout(Request $request): Response
    {
        $this->checkToken($request);
        $request->getSession()->invalidate();

        return $this->redirect('unishare_login', Response::HTTP_SEE_OTHER);
    }

    private function checkToken(Request $request): void
    {
        $token = $request->getSession()->get('demo_token');
        if (!is_string($token) || !hash_equals($token, $request->request->getString('token'))) {
            throw new AccessDeniedHttpException('Le formulaire a expiré. Rechargez la page.');
        }
    }

    private function redirect(string $route, int $status = Response::HTTP_FOUND): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate($route), $status);
    }
}

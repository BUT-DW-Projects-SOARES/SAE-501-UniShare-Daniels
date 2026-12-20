<?php

namespace App\Controller\Admin;

use App\Service\Admin\AdminData;
use App\Service\Common\PageView;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** Les mutations administratives exigent le rôle admin et un jeton CSRF propre à chaque action. */
abstract class AbstractAdminController
{
    public function __construct(
        private readonly PageView $view,
        protected readonly AdminData $data,
        private readonly UrlGeneratorInterface $urls,
        private readonly CsrfTokenManagerInterface $csrf,
        protected readonly Security $security,
    ) {}

    protected function render(Request $request, string $template, array $context): Response
    {
        $response = $this->view->render($request, 'admin/' . $template, $context);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    protected function checkToken(Request $request, string $id): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken($id, $request->request->getString('_csrf_token')))) {
            throw new AccessDeniedHttpException('Le jeton de sécurité est invalide.');
        }
    }

    protected function confirmedDeletion(Request $request, string $intent): bool
    {
        $this->checkToken($request, $intent);
        if (trim($request->request->getString('confirmation')) === 'SUPPRIMER') {
            return true;
        }

        $this->flash($request, 'error', 'Saisissez SUPPRIMER pour confirmer la suppression.');

        return false;
    }

    protected function page(Request $request): int
    {
        return max(1, min(100000, $request->query->getInt('page', 1)));
    }

    protected function flash(Request $request, string $type, string $message): void
    {
        $request
            ->getSession()
            ->getFlashBag()
            ->add('admin_' . $type, $message);
    }

    protected function redirect(string $route, array $parameters = []): RedirectResponse
    {
        return new RedirectResponse($this->urls->generate($route, $parameters), Response::HTTP_SEE_OTHER);
    }
}

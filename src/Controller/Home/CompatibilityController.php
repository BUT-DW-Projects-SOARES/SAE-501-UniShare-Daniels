<?php

namespace App\Controller\Home;

use App\Security\User;
use App\Service\Security\CompatibilityPreferences;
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

final class CompatibilityController
{
    public function __construct(
        private readonly CompatibilityPreferences $preferences,
        private readonly Security $security,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    #[Route('/compte/compatibilite', name: 'unishare_account_compatibility', methods: ['POST'])]
    public function update(Request $request): Response
    {
        $user = $this->security->getUser();
        if (
            !($user instanceof User) ||
            !$this->csrf->isTokenValid(
                new CsrfToken('account_compatibility', $request->request->getString('_csrf_token')),
            )
        ) {
            throw new AccessDeniedHttpException('Le formulaire a expiré. Rechargez la page.');
        }
        $payload = $request->request->all();
        try {
            $this->preferences->update(
                $user->getId(),
                $payload['attente_max_aller'] ?? null,
                $payload['attente_max_retour'] ?? null,
            );
            $request
                ->getSession()
                ->getFlashBag()
                ->add('account_success', 'Vos conseils de compatibilité ont été enregistrés.');
        } catch (RetryableException) {
            $request->getSession()->getFlashBag()->add('account_error', 'Le compte est occupé. Réessayez.');
        } catch (\DomainException $error) {
            $request->getSession()->getFlashBag()->add('account_error', $error->getMessage());
        }
        return new RedirectResponse($this->urls->generate('unishare_account'), Response::HTTP_SEE_OTHER, [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}

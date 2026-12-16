<?php

namespace App\Controller\Home;

use App\Security\User;
use App\Service\Notification\PushService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class PushController
{
    public function __construct(
        private readonly PushService $push,
        private readonly Security $security,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {}

    #[Route(
        '/compte/push/{action}',
        name: 'unishare_push',
        requirements: ['action' => 'activer|desactiver|etat'],
        methods: ['POST'],
    )]
    public function update(Request $request, string $action): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $user = $this->security->getUser();
        if (
            !($user instanceof User) ||
            !$this->csrf->isTokenValid(new CsrfToken('web_push', $request->request->getString('_csrf_token')))
        ) {
            return new JsonResponse(['message' => 'Session expirée. Rechargez la page.'], 403, $headers);
        }
        if (strlen($request->getContent()) > 10000) {
            return new JsonResponse(['message' => 'Abonnement Push invalide.'], 422, $headers);
        }
        try {
            if ($action === 'etat') {
                $input = json_decode($request->request->getString('subscription'), true, 8, JSON_THROW_ON_ERROR);
                $endpoint = $input['endpoint'] ?? null;
                if (!is_string($endpoint) || $endpoint === '' || strlen($endpoint) > 2048) {
                    throw new \DomainException('Abonnement Push invalide.');
                }
                $hash = hash('sha256', $endpoint);
                $registered = $this->push->isSubscribed($user->getId(), $hash);
                // À la déconnexion, cette empreinte permet de retirer uniquement l'abonnement de ce navigateur.
                if ($registered) {
                    $request->getSession()->set('push_subscription_hash', $hash);
                }
                return new JsonResponse(['registered' => $registered], 200, $headers);
            }
            if ($action === 'activer') {
                $input = json_decode($request->request->getString('subscription'), true, 8, JSON_THROW_ON_ERROR);
                if (!is_array($input)) {
                    throw new \DomainException('Abonnement Push invalide.');
                }
                $this->push->subscribe($user->getId(), $input);
                $request->getSession()->set('push_subscription_hash', hash('sha256', $input['endpoint']));
            } else {
                $this->push->disable($user->getId());
            }
            return new JsonResponse(['enabled' => $action === 'activer'], 200, $headers);
        } catch (\DomainException | \JsonException) {
            return new JsonResponse(
                ['message' => 'Impossible de modifier les notifications Push. Vérifiez l’abonnement et réessayez.'],
                422,
                $headers,
            );
        }
    }
}

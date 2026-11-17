<?php

namespace App\Controller\Home;

use App\Security\User;
use App\Service\Presence\IutPresence;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/** Les coordonnées restent dans la requête ponctuelle, sans journalisation. */
final class PresenceController
{
    public function __construct(
        private readonly IutPresence $presence,
        private readonly Security $security,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {}

    #[Route(
        '/compte/presence/{action}',
        name: 'unishare_presence',
        requirements: ['action' => 'confirmer|retirer'],
        methods: ['POST'],
    )]
    public function update(Request $request, string $action): JsonResponse
    {
        $payload = $request->request->all();
        $lieu = array_key_exists('lieu', $payload) ? $payload['lieu'] : 'iut';
        $position = [$payload['latitude'] ?? null, $payload['longitude'] ?? null, $payload['accuracy'] ?? null];
        foreach (['latitude', 'longitude', 'accuracy'] as $field) {
            $request->request->remove($field);
        }
        $user = $this->security->getUser();
        if (!($user instanceof User)) {
            return $this->response(['message' => 'Reconnectez-vous pour signaler votre présence.'], 403);
        }
        if (!$this->csrf->isTokenValid(new CsrfToken('iut_presence', $request->request->getString('_csrf_token')))) {
            return $this->response(['message' => 'Le formulaire a expiré. Rechargez la page.'], 403);
        }
        try {
            $label = IutPresence::label($lieu);
            $until = null;
            if ($action === 'confirmer') {
                $until = $this->presence->confirm($user->getId(), $position[0], $position[1], $position[2], $lieu);
            } else {
                $this->presence->revoke($user->getId());
            }
            return $this->response([
                'until' => $until?->format('Y-m-d\TH:i:s\Z'),
                'lieu' => $until ? $lieu : null,
                'label' => $until ? $label : null,
            ]);
        } catch (\DomainException $error) {
            return $this->response(['message' => $error->getMessage()], 422);
        }
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}

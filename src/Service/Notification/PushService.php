<?php

namespace App\Service\Notification;

use App\Service\Persistence\OrmStore;
use App\Security\User;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LogoutEvent;

final class PushService
{
    public const ACTIVE = 'email_verifie_le IS NOT NULL AND approuve_le IS NOT NULL AND suspendu_le IS NULL AND anonymise_le IS NULL';

    public function __construct(private readonly OrmStore $orm, private readonly PushConfiguration $configuration) {}

    public function subscribe(int $id, array $input): void
    {
        $data = PushValidator::validate($input);
        if ($this->configuration->publicKey() === '') {
            throw new \DomainException('Les notifications Push sont temporairement indisponibles.');
        }
        $this->orm->transactional(function () use ($id, $data): void {
            $db = $this->orm->connection();
            if (!$db->fetchOne('SELECT id FROM utilisateur WHERE id = ? AND ' . self::ACTIVE . ' FOR UPDATE', [$id])) {
                throw new \DomainException('Reconnectez-vous pour modifier les notifications.');
            }
            $existing = $this->orm->one('push_subscription', ['endpoint_hash' => $data['endpoint_hash']]);
            if ($existing !== null && (int) $existing['utilisateur_id'] !== $id) {
                throw new \DomainException(
                    'Cet abonnement ne peut pas être utilisé. Réinitialisez les notifications du navigateur.',
                );
            }
            if ($existing === null && count($this->orm->rows('push_subscription', ['utilisateur_id' => $id])) >= 5) {
                throw new \DomainException(
                    'La limite de cinq appareils est atteinte. Désactivez puis réactivez les notifications.',
                );
            }
            if ($existing !== null) {
                $this->orm->update('push_subscription', $data, ['id' => $existing['id']]);
            } else {
                $this->orm->insert(
                    'push_subscription',
                    $data + ['utilisateur_id' => $id, 'cree_le' => gmdate('Y-m-d H:i:s')],
                );
            }
            $this->orm->update('utilisateur', ['notifications_push' => 1], ['id' => $id]);
        });
    }

    public function disable(int $id): void
    {
        $this->orm->transactional(function () use ($id): void {
            $this->orm->connection()->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$id]);
            $this->orm->update('utilisateur', ['notifications_push' => 0], ['id' => $id]);
            $this->orm->delete('push_subscription', ['utilisateur_id' => $id]);
        });
    }

    /** Retirer cet appareil avant l’invalidation de session par Symfony. */
    #[AsEventListener(priority: 128)]
    public function onLogout(LogoutEvent $event): void
    {
        $user = $event->getToken()?->getUser();
        $request = $event->getRequest();
        $hash = $request->hasSession() ? $request->getSession()->get('push_subscription_hash') : null;
        if ($user instanceof User && is_string($hash)) {
            $this->orm->delete('push_subscription', ['utilisateur_id' => $user->getId(), 'endpoint_hash' => $hash]);
        }
    }

    public function enqueue(int $id, int $notification): void
    {
        $db = $this->orm->connection();
        if (
            !$db->fetchOne('SELECT id FROM utilisateur WHERE id = ? AND notifications_push = 1 AND ' . self::ACTIVE, [
                $id,
            ])
        ) {
            return;
        }
        // La lecture courante garde les FK stables jusqu’au commit métier.
        $subscriptions = $db->fetchFirstColumn(
            'SELECT id FROM push_subscription WHERE utilisateur_id = ? ORDER BY id FOR UPDATE',
            [$id],
        );
        foreach ($subscriptions as $subscription) {
            $now = gmdate('Y-m-d H:i:s');
            $this->orm->insert('push_outbox', [
                'subscription_id' => (int) $subscription,
                'notification_id' => $notification,
                'tentatives' => 0,
                'cree_le' => $now,
                'disponible_le' => $now,
            ]);
        }
    }
}

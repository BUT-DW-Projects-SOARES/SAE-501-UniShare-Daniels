<?php

namespace App\Service\Notification;

use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;

/** Conserve la trace administrative quand un utilisateur masque son historique personnel. */
final class NotificationService
{
    private readonly Connection $connection;

    public function __construct(private readonly OrmStore $orm, private readonly PushService $push)
    {
        $this->connection = $orm->connection();
    }

    public function publish(int $userId, string $type, string $message, ?int $actorId = null): void
    {
        $this->orm->transactional(function () use ($userId, $type, $message, $actorId): void {
            $site = (bool) $this->connection->fetchOne(
                'SELECT notifications_site FROM utilisateur WHERE id = ? FOR UPDATE',
                [$userId],
            );
            $notification = $this->orm->insert('notification', [
                'utilisateur_id' => $userId,
                'type' => $type,
                'contenu' => $message,
                'acteur_id' => $actorId,
                'cree_le' => gmdate('Y-m-d H:i:s'),
                // Le canal du site reste indépendant des Push et de la trace administrative.
                'masquee_le' => $site ? null : gmdate('Y-m-d H:i:s'),
            ]);
            $this->push->enqueue($userId, $notification->getId());
        });
    }

    /** @return array{notifications_site: bool, notifications_email: bool, notifications_push: bool} */
    public function preferences(int $userId): array
    {
        $user = $this->connection->fetchAssociative(
            'SELECT notifications_site, notifications_email, notifications_push FROM utilisateur WHERE id = ?',
            [$userId],
        );
        return [
            'notifications_site' => (bool) ($user['notifications_site'] ?? false),
            'notifications_email' => (bool) ($user['notifications_email'] ?? false),
            'notifications_push' => (bool) ($user['notifications_push'] ?? false),
        ];
    }

    public function savePreferences(int $userId, bool $site, bool $email, bool $disableAll): void
    {
        $this->orm->transactional(function () use ($userId, $site, $email, $disableAll): void {
            if (
                !$this->connection->fetchOne(
                    'SELECT id FROM utilisateur WHERE id = ? AND ' . PushService::ACTIVE . ' FOR UPDATE',
                    [$userId],
                )
            ) {
                throw new \DomainException('Reconnectez-vous pour modifier les notifications.');
            }
            $this->orm->update(
                'utilisateur',
                [
                    'notifications_site' => !$disableAll && $site,
                    'notifications_email' => !$disableAll && $email,
                ],
                ['id' => $userId],
            );
            if ($disableAll) {
                $this->push->disable($userId);
            }
        });
    }

    /** @return list<array<string, mixed>> */
    public function listForUser(int $userId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id, contenu, cree_le, lue_le FROM notification WHERE utilisateur_id = ? AND masquee_le IS NULL ORDER BY cree_le DESC, id DESC',
            [$userId],
        );
    }

    public function countUnread(int $userId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM notification WHERE utilisateur_id = ? AND masquee_le IS NULL AND lue_le IS NULL',
            [$userId],
        );
    }

    public function markRead(int $userId, int $id): void
    {
        $this->connection->executeStatement(
            'UPDATE notification SET lue_le = UTC_TIMESTAMP() WHERE utilisateur_id = ? AND id = ? AND masquee_le IS NULL AND lue_le IS NULL',
            [$userId, $id],
        );
        $this->orm->manager()->clear();
    }

    public function markAllRead(int $userId): void
    {
        $this->connection->executeStatement(
            'UPDATE notification SET lue_le = UTC_TIMESTAMP() WHERE utilisateur_id = ? AND masquee_le IS NULL AND lue_le IS NULL',
            [$userId],
        );
        $this->orm->manager()->clear();
    }

    public function clearHistory(int $userId): void
    {
        $this->connection->executeStatement(
            'UPDATE notification SET masquee_le = UTC_TIMESTAMP() WHERE utilisateur_id = ? AND masquee_le IS NULL',
            [$userId],
        );
        $this->orm->manager()->clear();
    }
}

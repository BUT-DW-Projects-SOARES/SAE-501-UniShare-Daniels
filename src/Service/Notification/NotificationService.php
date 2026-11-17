<?php

namespace App\Service\Notification;

use Doctrine\DBAL\Connection;

/** Conserve la trace administrative quand un utilisateur masque son historique personnel. */
final class NotificationService
{
    public function __construct(private readonly Connection $connection) {}

    public function publish(int $userId, string $type, string $message, ?int $actorId = null): void
    {
        $this->connection->executeStatement(
            'INSERT INTO notification (utilisateur_id, type, contenu, acteur_id, cree_le) VALUES (?, ?, ?, ?, UTC_TIMESTAMP())',
            [$userId, $type, $message, $actorId],
        );
    }

    /** @return list<array<string, mixed>> */
    public function listForUser(int $userId): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id, contenu, cree_le, lue_le FROM notification
             WHERE utilisateur_id = ? AND masquee_le IS NULL
             ORDER BY cree_le DESC, id DESC',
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
            'UPDATE notification SET lue_le = UTC_TIMESTAMP()
             WHERE utilisateur_id = ? AND id = ? AND masquee_le IS NULL AND lue_le IS NULL',
            [$userId, $id],
        );
    }

    public function markAllRead(int $userId): void
    {
        $this->connection->executeStatement(
            'UPDATE notification SET lue_le = UTC_TIMESTAMP()
             WHERE utilisateur_id = ? AND masquee_le IS NULL AND lue_le IS NULL',
            [$userId],
        );
    }

    public function clearHistory(int $userId): void
    {
        // Conserver le suivi administratif après le retrait de l'historique personnel.
        $this->connection->executeStatement(
            'UPDATE notification SET masquee_le = UTC_TIMESTAMP() WHERE utilisateur_id = ? AND masquee_le IS NULL',
            [$userId],
        );
    }
}

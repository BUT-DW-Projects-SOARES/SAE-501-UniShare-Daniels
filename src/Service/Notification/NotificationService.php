<?php

namespace App\Service\Notification;

use App\Service\Common\HistoryPage;
use App\Security\User;
use App\Service\Covoiturage\DemoFixtures;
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

    public static function preview(string $type, string $body): string
    {
        return match ($type) {
            'trajet_message' => 'Message privé de covoiturage.',
            'reservation', 'trajet_invitation_acceptee', 'trajet_invitation', 'trajet_conducteur' => explode(
                ' Commentaire : ',
                $body,
                2,
            )[0],
            default => $body,
        };
    }

    public function publish(
        int $userId,
        string $type,
        string $message,
        ?int $actorId = null,
        bool $sendEmail = false,
        string $sitePrefix = '',
        ?int $rideId = null,
    ): ?int {
        return $this->orm->transactional(function () use (
            $userId,
            $type,
            $message,
            $actorId,
            $sendEmail,
            $sitePrefix,
            $rideId,
        ): ?int {
            $user = $this->connection->fetchAssociative(
                'SELECT notifications_site, email, (notifications_email = 1 AND ' .
                    PushService::ACTIVE .
                    ') AS eligible_mail FROM utilisateur WHERE id = ? FOR UPDATE',
                [$userId],
            );
            $notification = $this->orm->insert('notification', [
                'utilisateur_id' => $userId,
                'type' => $type,
                'contenu' => $sitePrefix . $message,
                'acteur_id' => $actorId,
                'cree_le' => gmdate('Y-m-d H:i:s'),
                // Le canal du site reste indépendant des Push et de la trace administrative.
                'masquee_le' => $user['notifications_site'] ?? false ? null : gmdate('Y-m-d H:i:s'),
            ]);
            $id = $notification->getId();
            if ($rideId !== null) {
                DemoFixtures::markRideNotification($this->connection, $rideId, $id);
            }
            $this->push->enqueue($userId, $id);
            if (
                !$sendEmail ||
                !($user['eligible_mail'] ?? false) ||
                User::isDemoAddress(mb_strtolower(trim($user['email'])))
            ) {
                return null;
            }
            $this->connection->executeStatement(
                "INSERT INTO ride_mail_outbox (notification_id, etat, debut_contenu, disponible_le, cree_le)
                 VALUES (?, 'en_attente', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
                [$id, mb_strlen($sitePrefix)],
            );

            return $id;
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
            if (!$email || $disableAll) {
                $this->discardPendingRideMail($userId);
            }
        });
    }

    public function discardPendingRideMail(int $userId): void
    {
        $this->connection->executeStatement(
            "DELETE m FROM ride_mail_outbox m JOIN notification n ON n.id = m.notification_id
             WHERE n.utilisateur_id = ? AND m.etat <> 'incertain'",
            [$userId],
        );
    }

    /** @return list<array<string, mixed>> */
    public function listForUser(int $userId): array
    {
        return $this->pageForUser($userId, 1)['rows'];
    }

    public function pageForUser(int $userId, mixed $page): array
    {
        return HistoryPage::fetch(
            $this->connection,
            'SELECT id, type, contenu, cree_le, lue_le FROM notification WHERE utilisateur_id = ? AND masquee_le IS NULL ORDER BY cree_le DESC, id DESC',
            [$userId],
            $page,
        );
    }

    public function pushDetail(int $userId, int $id): ?string
    {
        $body = $this->connection->fetchOne(
            "SELECT contenu FROM notification WHERE utilisateur_id = ? AND id = ?
             AND (masquee_le IS NULL OR lue_le IS NULL)
             AND type IN ('trajet_message', 'reservation', 'trajet_invitation_acceptee', 'trajet_invitation', 'trajet_conducteur')",
            [$userId, $id],
        );

        return $body === false ? null : $body;
    }

    public function countUnread(int $userId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM notification WHERE utilisateur_id = ? AND masquee_le IS NULL AND lue_le IS NULL',
            [$userId],
        );
    }

    public function markRead(int $userId, int $id): bool
    {
        $changed = $this->connection->executeStatement(
            'UPDATE notification SET lue_le = UTC_TIMESTAMP() WHERE utilisateur_id = ? AND id = ? AND masquee_le IS NULL AND lue_le IS NULL',
            [$userId, $id],
        );
        $this->orm->manager()->clear();

        return $changed > 0;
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
            'UPDATE notification SET masquee_le = COALESCE(masquee_le, UTC_TIMESTAMP()),
             lue_le = COALESCE(lue_le, UTC_TIMESTAMP())
             WHERE utilisateur_id = ? AND (masquee_le IS NULL OR lue_le IS NULL)',
            [$userId],
        );
        $this->orm->manager()->clear();
    }
}

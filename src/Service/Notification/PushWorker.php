<?php

namespace App\Service\Notification;

use App\Service\Persistence\OrmStore;

/** Le verrou évite les doubles envois, sans transaction pendant le réseau. */
final class PushWorker
{
    public function __construct(private readonly OrmStore $orm, private readonly PushTransport $transport) {}

    public function run(int $limit = 20): int
    {
        if ($this->orm->connection()->isTransactionActive()) {
            throw new \LogicException('Le worker doit être exécuté après commit.');
        }
        return $this->orm->exclusive('push-worker', function () use ($limit): int {
            $db = $this->orm->connection();
            $db->executeStatement(
                'DELETE s FROM push_subscription s JOIN utilisateur u ON u.id = s.utilisateur_id WHERE u.notifications_push = 0 OR u.suspendu_le IS NOT NULL OR u.anonymise_le IS NOT NULL OR u.approuve_le IS NULL OR u.email_verifie_le IS NULL',
            );
            $db->executeStatement(
                'DELETE FROM push_outbox WHERE cree_le < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY) OR tentatives >= 5',
            );
            $ids = $db->fetchFirstColumn(
                'SELECT id FROM push_outbox WHERE disponible_le <= UTC_TIMESTAMP() ORDER BY id LIMIT ' .
                    max(1, min(100, $limit)),
            );
            $start = microtime(true);
            $processed = 0;
            foreach ($ids as $id) {
                if (microtime(true) - $start > 45) {
                    break;
                }
                $row = $db->fetchAssociative(
                    'SELECT o.id AS outbox_id, o.tentatives, s.id AS subscription_id, s.endpoint, s.p256dh, s.auth FROM push_outbox o JOIN push_subscription s ON s.id = o.subscription_id JOIN utilisateur u ON u.id = s.utilisateur_id WHERE o.id = ? AND u.notifications_push = 1 AND u.' .
                        str_replace(' AND ', ' AND u.', PushService::ACTIVE),
                    [$id],
                );
                if (!$row) {
                    $db->delete('push_outbox', ['id' => $id]);
                    continue;
                }
                try {
                    $status = $this->transport->send($row);
                } catch (\DomainException) {
                    $status = 400;
                } catch (\Throwable) {
                    $status = 503;
                }
                $processed++;
                if (in_array($status, [404, 410], true)) {
                    $db->delete('push_subscription', ['id' => $row['subscription_id']]);
                } elseif (
                    ($status >= 200 && $status < 300) ||
                    (!in_array($status, [408, 425, 429], true) && $status < 500) ||
                    (int) $row['tentatives'] >= 4
                ) {
                    $db->delete('push_outbox', ['id' => $id]);
                } else {
                    $attempt = (int) $row['tentatives'] + 1;
                    $db->update(
                        'push_outbox',
                        [
                            'tentatives' => $attempt,
                            'disponible_le' => gmdate('Y-m-d H:i:s', time() + min(3600, 60 * 2 ** $attempt)),
                        ],
                        ['id' => $id],
                    );
                }
            }
            $this->orm->manager()->clear();
            return $processed;
        }) ?? 0;
    }
}

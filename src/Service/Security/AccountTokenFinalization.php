<?php

namespace App\Service\Security;

use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;

final class AccountTokenFinalization
{
    public function __construct(private readonly OrmStore $orm) {}

    public function recordAndFinalize(int $jetonId, bool $sent): void
    {
        $db = $this->orm->connection();
        if ($db->isTransactionActive()) {
            throw new \LogicException('La finalisation SMTP doit être enregistrée après commit.');
        }

        $this->withShortLockTimeout($db, function () use ($jetonId, $sent): void {
            // Sans clé étrangère, l'écriture reste indépendante du verrou sur le jeton.
            $this->orm->transactionalWithRetry(
                static fn(Connection $db): int => $db->executeStatement(
                    'INSERT INTO jeton_finalisation (jeton_id, envoye, disponible_le) VALUES (?, ?, UTC_TIMESTAMP())
                     ON DUPLICATE KEY UPDATE jeton_id = jeton_id',
                    [$jetonId, (int) $sent],
                ),
            );
            try {
                $this->finalize($jetonId);
            } catch (RetryableException) {
                // Le résultat SMTP est déjà durable et sera repris par la tâche planifiée.
            }
        });
    }

    /** @return array{processed: int, deferred: int} */
    public function run(): array
    {
        $db = $this->orm->connection();
        if ($db->isTransactionActive()) {
            throw new \LogicException('Le worker doit être exécuté après commit.');
        }

        return $this->orm->exclusive('account-token-finalization', function () use ($db): array {
            $stats = ['processed' => 0, 'deferred' => 0];
            $ids = $db->fetchFirstColumn(
                'SELECT jeton_id FROM jeton_finalisation
                 WHERE disponible_le <= UTC_TIMESTAMP() ORDER BY disponible_le, jeton_id LIMIT 20',
            );
            if ($ids === []) {
                return $stats;
            }
            return $this->withShortLockTimeout($db, function () use ($db, $ids, $stats): array {
                $deadline = hrtime(true) + 30_000_000_000;
                foreach ($ids as $id) {
                    if (hrtime(true) >= $deadline) {
                        break;
                    }
                    try {
                        $stats['processed'] += (int) $this->finalize((int) $id);
                    } catch (RetryableException) {
                        $this->defer($db, (int) $id);
                        ++$stats['deferred'];
                    }
                }

                return $stats;
            });
        }) ?? ['processed' => 0, 'deferred' => 0];
    }

    private function withShortLockTimeout(Connection $db, callable $operation): mixed
    {
        $originalTimeout = (int) $db->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        $db->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            return $operation();
        } finally {
            $db->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . $originalTimeout);
        }
    }

    private function finalize(int $jetonId): bool
    {
        $processed = $this->orm->transactionalWithRetry(function (Connection $db) use ($jetonId): bool {
            $userId = $db->fetchOne('SELECT utilisateur_id FROM jeton_compte WHERE id = ?', [$jetonId]);
            $userExists =
                $userId !== false &&
                $db->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$userId]) !== false;
            $sent = $db->fetchOne('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ? FOR UPDATE', [$jetonId]);
            if ($sent === false) {
                return false;
            }

            if ($userExists) {
                $token = $db->fetchAssociative(
                    'SELECT type, utilise_le, expire_le > UTC_TIMESTAMP() AS valide
                     FROM jeton_compte WHERE id = ? AND utilisateur_id = ? FOR UPDATE',
                    [$jetonId, $userId],
                );
                if ($token && $token['utilise_le'] === null) {
                    if (!(bool) $sent) {
                        $db->delete('jeton_compte', ['id' => $jetonId]);
                    } elseif ((bool) $token['valide']) {
                        $db->executeStatement(
                            'UPDATE jeton_compte SET utilise_le = UTC_TIMESTAMP()
                             WHERE utilisateur_id = ? AND type = ? AND id < ? AND utilise_le IS NULL',
                            [$userId, $token['type'], $jetonId],
                        );
                    }
                }
            }

            $db->delete('jeton_finalisation', ['jeton_id' => $jetonId]);

            return true;
        });
        if ($processed) {
            $this->orm->manager()->clear();
        }

        return $processed;
    }

    private function defer(Connection $db, int $jetonId): void
    {
        try {
            $db->executeStatement(
                'UPDATE jeton_finalisation SET disponible_le = UTC_TIMESTAMP() + INTERVAL 1 MINUTE
                 WHERE jeton_id = ? AND disponible_le <= UTC_TIMESTAMP()',
                [$jetonId],
            );
        } catch (RetryableException) {
            // Un autre traitement peut encore verrouiller la tâche.
        }
    }
}

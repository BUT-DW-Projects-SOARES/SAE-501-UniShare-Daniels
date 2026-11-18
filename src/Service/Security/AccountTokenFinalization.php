<?php

namespace App\Service\Security;

use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

final class AccountTokenFinalization
{
    public function __construct(
        private readonly OrmStore $orm,
        private readonly ?LoggerInterface $logger = null,
        #[Autowire('%account_token_receipt_directory%')] private readonly ?string $receiptDirectory = null,
    ) {}

    public function enqueue(Connection $db, int $jetonId, string $expiry): void
    {
        $db->executeStatement(
            'INSERT INTO jeton_finalisation (jeton_id, envoye, disponible_le, cree_le)
             VALUES (?, NULL, ?, UTC_TIMESTAMP())',
            [$jetonId, $expiry],
        );
    }

    public function recordAndFinalize(int $jetonId, bool $sent): void
    {
        $db = $this->orm->connection();
        if ($db->isTransactionActive()) {
            throw new \LogicException('La finalisation SMTP doit être enregistrée après commit.');
        }

        $confirmed = false;
        try {
            $this->withShortLockTimeout($db, function () use ($jetonId, $sent, &$confirmed): void {
                $this->confirm($jetonId, $sent);
                $confirmed = true;
                $this->finalize($jetonId);
            });
        } catch (Exception | RetryableException) {
            if (!$confirmed && $this->receiptDirectory !== null) {
                try {
                    $filesystem = new Filesystem();
                    $filesystem->mkdir($this->receiptDirectory, 0o700);
                    $filesystem->dumpFile($this->receiptDirectory . '/' . $jetonId . '.result', (string) (int) $sent);
                } catch (IOExceptionInterface) {
                    $this->logger?->error('Le résultat SMTP d’un lien de compte reste indéterminé.');
                }
            }
            $this->logger?->warning('La confirmation ou la finalisation SMTP d’un lien de compte a échoué.');
        }
    }

    public function consume(Connection $db, int $userId, string $type, string $hash): bool
    {
        $token = $db->fetchAssociative(
            'SELECT j.id, f.jeton_id, f.envoye FROM jeton_compte j LEFT JOIN jeton_finalisation f ON f.jeton_id = j.id
             WHERE j.utilisateur_id = ? AND j.type = ? AND j.jeton_hash = ?
               AND j.utilise_le IS NULL AND j.expire_le > UTC_TIMESTAMP() FOR UPDATE',
            [$userId, $type, $hash],
        );
        if (
            $token === false ||
            ($token['jeton_id'] !== null && $this->outcome($token['id'], $token['envoye']) === false)
        ) {
            return false;
        }
        $jetonId = (int) $token['id'];
        // Une lecture verrouillée voit un résultat SMTP confirmé après le début de la transaction.
        $replacements = $db->fetchAllAssociative(
            'SELECT j.id, f.envoye FROM jeton_compte j JOIN jeton_finalisation f ON f.jeton_id = j.id
             WHERE j.utilisateur_id = ? AND j.type = ? AND j.id > ? AND j.utilise_le IS NULL
               AND j.expire_le > UTC_TIMESTAMP() AND (f.envoye IS NULL OR f.envoye = 1) FOR UPDATE',
            [$userId, $type, $jetonId],
        );
        foreach ($replacements as $replacement) {
            if ($this->outcome($replacement['id'], $replacement['envoye']) === true) {
                return false;
            }
        }

        if (
            $db->executeStatement(
                'UPDATE jeton_compte SET utilise_le = UTC_TIMESTAMP() WHERE id = ? AND expire_le > UTC_TIMESTAMP()',
                [$jetonId],
            ) !== 1
        ) {
            return false;
        }

        $db->executeStatement(
            'UPDATE jeton_compte SET utilise_le = UTC_TIMESTAMP()
             WHERE utilisateur_id = ? AND type = ? AND utilise_le IS NULL',
            [$userId, $type],
        );

        return true;
    }

    public function blocksValidationResend(Connection $db, int $userId, string $now, int $cooldown): bool
    {
        $jobs = $db->fetchAllAssociative(
            "SELECT j.id, f.envoye, TIMESTAMPDIFF(SECOND, f.cree_le, ?) < ? AS recent
             FROM jeton_compte j JOIN jeton_finalisation f ON f.jeton_id = j.id
             WHERE j.utilisateur_id = ? AND j.type = 'validation_email' AND j.utilise_le IS NULL
               AND j.expire_le > ? AND (f.envoye IS NULL OR f.envoye = 1) FOR UPDATE",
            [$now, $cooldown, $userId, $now],
        );
        foreach ($jobs as $job) {
            $sent = $this->outcome($job['id'], $job['envoye']);
            if ($sent === true || ($sent === null && (bool) $job['recent'])) {
                return true;
            }
        }

        return false;
    }

    public function blocksPasswordReset(Connection $db, int $userId): bool
    {
        // Le verrou du compte sérialise les demandes sans verrouiller une plage de jetons.
        $tokens = $db->fetchAllAssociative(
            "SELECT j.id, f.jeton_id, f.envoye FROM jeton_compte j LEFT JOIN jeton_finalisation f ON f.jeton_id = j.id
             WHERE j.utilisateur_id = ? AND j.type = 'reinitialisation' AND j.utilise_le IS NULL
               AND j.expire_le > UTC_TIMESTAMP() + INTERVAL 59 MINUTE",
            [$userId],
        );
        foreach ($tokens as $token) {
            if ($token['jeton_id'] === null) {
                return true;
            }
            $sent = $token['envoye'];
            if ($sent === null) {
                // Le cron peut confirmer le résultat puis retirer le reçu après le snapshot.
                $job = $this->withShortLockTimeout(
                    $db,
                    static fn(): array|false => $db->fetchAssociative(
                        'SELECT envoye FROM jeton_finalisation WHERE jeton_id = ? FOR UPDATE',
                        [$token['jeton_id']],
                    ),
                );
                if ($job === false) {
                    return true;
                }
                $sent = $job['envoye'];
            }
            if ($this->outcome($token['id'], $sent) !== false) {
                return true;
            }
        }

        return false;
    }

    private function outcome(int $id, bool|int|string|null $sent): ?bool
    {
        if ($sent !== null) {
            return (bool) $sent;
        }
        if ($this->receiptDirectory === null) {
            return null;
        }
        $path = $this->receiptDirectory . '/' . $id . '.result';

        return match (is_file($path) ? @file_get_contents($path) : false) {
            '1' => true,
            '0' => false,
            default => null,
        };
    }

    private function confirm(int $id, bool $sent): void
    {
        // Sans clé étrangère, l'écriture reste indépendante du verrou sur le jeton.
        $this->orm->transactionalWithRetry(function (Connection $db) use ($id, $sent): int {
            try {
                return $db->executeStatement(
                    'UPDATE jeton_finalisation SET envoye = ?, disponible_le = UTC_TIMESTAMP()
                     WHERE jeton_id = ? AND envoye IS NULL',
                    [(int) $sent, $id],
                );
            } catch (DriverException $error) {
                throw $this->normalizeConnectionLoss($db, $error);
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
            return $this->withShortLockTimeout($db, function () use ($db, $stats): array {
                $deadline = hrtime(true) + 30_000_000_000;
                $this->restoreReceipts($db, $deadline);
                $jobs = $db->fetchAllAssociative(
                    'SELECT jeton_id, envoye FROM jeton_finalisation
                     WHERE disponible_le <= UTC_TIMESTAMP() ORDER BY disponible_le, jeton_id LIMIT 20',
                );
                foreach ($jobs as $job) {
                    if (hrtime(true) >= $deadline) {
                        break;
                    }
                    $id = (int) $job['jeton_id'];
                    try {
                        if ($job['envoye'] === null) {
                            // Le retrait conditionnel laisse passer une confirmation concurrente.
                            $removed = $this->orm->transactionalWithRetry(
                                static fn(Connection $db): int => $db->executeStatement(
                                    'DELETE FROM jeton_finalisation
                                     WHERE jeton_id = ? AND envoye IS NULL AND disponible_le <= UTC_TIMESTAMP()',
                                    [$id],
                                ),
                            );
                            $stats['processed'] += $removed;
                            continue;
                        }
                        $stats['processed'] += (int) $this->finalize($id);
                    } catch (RetryableException) {
                        $this->defer($db, $id);
                        ++$stats['deferred'];
                    }
                }

                return $stats;
            });
        }) ?? ['processed' => 0, 'deferred' => 0];
    }

    private function restoreReceipts(Connection $db, int|float $deadline): void
    {
        if ($this->receiptDirectory === null || !is_dir($this->receiptDirectory)) {
            return;
        }
        $filesystem = new Filesystem();
        $restored = 0;
        try {
            $entries = new \DirectoryIterator($this->receiptDirectory);
        } catch (\UnexpectedValueException) {
            $this->logger?->warning('Les résultats SMTP de secours sont inaccessibles.');
            return;
        }
        foreach ($entries as $file) {
            if ($restored >= 20 || hrtime(true) >= $deadline) {
                break;
            }
            if (!preg_match('/^([1-9][0-9]*)\.result$/D', $file->getFilename(), $matches)) {
                continue;
            }
            $id = (int) $matches[1];
            $sent = $this->outcome($id, null);
            if ($sent === null || @filemtime($file->getPathname()) > time()) {
                continue;
            }
            ++$restored;
            try {
                $this->confirm($id, $sent);
                $filesystem->remove($file->getPathname());
            } catch (Exception | RetryableException | IOExceptionInterface $error) {
                if ($error instanceof DriverException) {
                    $error = $this->normalizeConnectionLoss($db, $error);
                }
                // Le verrou du lot appartenait à la session perdue.
                if (!$db->isConnected()) {
                    throw $error;
                }
                @touch($file->getPathname(), time() + 120);
                $this->logger?->warning('Un résultat SMTP de secours reste à traiter.');
            }
        }
    }

    private function withShortLockTimeout(Connection $db, callable $operation): mixed
    {
        $originalTimeout = (int) $db->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        $db->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        try {
            return $operation();
        } catch (DriverException $error) {
            throw $this->normalizeConnectionLoss($db, $error);
        } finally {
            // Restaurer le délai sur une autre session provoquerait une reconnexion.
            if ($db->isConnected()) {
                $db->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . $originalTimeout);
            }
        }
    }

    private function normalizeConnectionLoss(Connection $db, DriverException $error): DriverException
    {
        if (!OrmStore::isConnectionLoss($error)) {
            return $error;
        }

        $db->close();
        // DBAL doit sauter le rollback lorsque la session de la transaction a disparu.
        return $error instanceof ConnectionLost
            ? $error
            : new ConnectionLost($error->getPrevious(), $error->getQuery());
    }

    private function finalize(int $jetonId): bool
    {
        $processed = $this->orm->transactionalWithRetry(function (Connection $db) use ($jetonId): bool {
            $userId = $db->fetchOne('SELECT utilisateur_id FROM jeton_compte WHERE id = ?', [$jetonId]);
            $userExists =
                $userId !== false &&
                $db->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$userId]) !== false;
            $job = $db->fetchAssociative('SELECT envoye FROM jeton_finalisation WHERE jeton_id = ? FOR UPDATE', [
                $jetonId,
            ]);
            if ($job === false || $job['envoye'] === null) {
                return false;
            }

            if ($userExists) {
                $token = $db->fetchAssociative(
                    'SELECT type, utilise_le, expire_le > UTC_TIMESTAMP() AS valide
                     FROM jeton_compte WHERE id = ? AND utilisateur_id = ? FOR UPDATE',
                    [$jetonId, $userId],
                );
                if ($token && $token['utilise_le'] === null) {
                    if (!(bool) $job['envoye']) {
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

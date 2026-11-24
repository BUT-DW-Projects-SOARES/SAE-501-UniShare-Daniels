<?php

namespace App\Service\Ade;

use App\Service\Persistence\OrmStore;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\ConnectionLost;

/** Répartit les imports réguliers sans exposer les liens privés. */
final class ScheduledCalendarSync
{
    public const PROJECT_ID_SETTING = 'ade_project_id';
    public const REFRESH_INTERVAL_SECONDS = 86400;

    private const PROJECT_CHECK_SETTING = 'ade_project_checked_at';

    public function __construct(
        private readonly OrmStore $orm,
        private readonly CalendarImport $import,
        private readonly ?AdeProjectApi $projects = null,
    ) {}

    public function run(
        int $limit = 20,
        bool $dryRun = false,
        ?callable $clock = null,
        ?DateTimeImmutable $now = null,
    ): array {
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('La limite doit être comprise entre 1 et 100.');
        }
        $clock ??= static fn(): float => hrtime(true) / 1_000_000_000;
        $started = $clock();
        $result = [
            'selectionnes' => 0,
            'reussi' => 0,
            'echec' => 0,
            'ignore' => 0,
            'verrouille' => false,
            'projet_actualise' => null,
        ];
        $select = function () use ($limit): array {
            return $this->orm->connection()->fetchAllAssociative(
                'SELECT c.* FROM calendrier_ade c JOIN utilisateur u ON u.id = c.utilisateur_id
                WHERE u.email_verifie_le IS NOT NULL AND u.approuve_le IS NOT NULL
                AND u.suspendu_le IS NULL AND u.anonymise_le IS NULL
                AND c.url_ical_chiffree <> \'\'
                AND (c.derniere_tentative_le IS NULL OR c.derniere_tentative_le <= ?)
                ORDER BY c.derniere_tentative_le ASC, c.id ASC LIMIT ' . $limit,
                [gmdate('Y-m-d H:i:s', time() - self::REFRESH_INTERVAL_SECONDS)],
            );
        };
        if ($dryRun) {
            $result['selectionnes'] = count($select());
            return $result;
        }
        $batch = $this->orm->exclusive('ade-scheduled-sync', function () use (
            $select,
            $result,
            $started,
            $clock,
            $now,
        ): array {
            $result['projet_actualise'] = $this->refreshProject($now ?? new DateTimeImmutable());
            $snapshots = $select();
            $result['selectionnes'] = count($snapshots);
            foreach ($snapshots as $snapshot) {
                // Réserver la durée HTTP maximale avant de commencer un import.
                if ($clock() - $started >= 285) {
                    break;
                }
                try {
                    ++$result[$this->import->syncExisting($snapshot)];
                } catch (ConnectionLost $error) {
                    // Le verrou de synchronisation appartenait à la session perdue.
                    throw $error;
                } catch (\Throwable) {
                    ++$result['echec'];
                }
            }
            return $result;
        });
        if ($batch === null) {
            $result['verrouille'] = true;
        }
        return $batch ?? $result;
    }

    public function syncForUser(int $userId): void
    {
        $snapshot = $this->orm->connection()->fetchAssociative(
            "SELECT * FROM calendrier_ade WHERE utilisateur_id = ? AND url_ical_chiffree <> ''
             AND (derniere_tentative_le IS NULL OR derniere_tentative_le <= ?)",
            [$userId, gmdate('Y-m-d H:i:s', time() - self::REFRESH_INTERVAL_SECONDS)],
        );
        if ($snapshot) {
            $this->import->syncExisting($snapshot);
        }
    }

    private function refreshProject(DateTimeImmutable $now): ?bool
    {
        if (!$this->projects?->isConfigured()) {
            return null;
        }

        $lastCheck = (int) ($this->orm->one('parametre', ['cle' => self::PROJECT_CHECK_SETTING])['valeur'] ?? 0);
        if (
            $lastCheck > 0 &&
            $lastCheck <= $now->getTimestamp() &&
            $now->getTimestamp() - $lastCheck < 3600 &&
            AdeProjectApi::academicYear($now) === AdeProjectApi::academicYear(new DateTimeImmutable('@' . $lastCheck))
        ) {
            return null;
        }

        $id = $this->projects->projectId($now);
        if ($id !== null) {
            $this->orm->save('parametre', ['cle' => self::PROJECT_ID_SETTING], ['valeur' => $id]);
        }

        $this->orm->save(
            'parametre',
            ['cle' => self::PROJECT_CHECK_SETTING],
            ['valeur' => (string) $now->getTimestamp()],
        );
        return $id !== null;
    }
}

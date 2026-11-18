<?php

namespace App\Service\Ade;

use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\Exception\ConnectionLost;

/** Répartit les imports réguliers sans exposer les liens privés. */
final class ScheduledCalendarSync
{
    public function __construct(private readonly OrmStore $orm, private readonly CalendarImport $import) {}

    public function run(int $limit = 20, bool $dryRun = false, ?callable $clock = null): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('La limite doit être comprise entre 1 et 100.');
        }
        $clock ??= static fn(): float => hrtime(true) / 1_000_000_000;
        $started = $clock();
        $result = ['selectionnes' => 0, 'reussi' => 0, 'echec' => 0, 'ignore' => 0, 'verrouille' => false];
        $select = function () use ($limit): array {
            return $this->orm->connection()->fetchAllAssociative(
                'SELECT c.* FROM calendrier_ade c JOIN utilisateur u ON u.id = c.utilisateur_id
                WHERE u.email_verifie_le IS NOT NULL AND u.approuve_le IS NOT NULL
                AND u.suspendu_le IS NULL AND u.anonymise_le IS NULL
                AND c.url_ical_chiffree <> \'\'
                AND (c.derniere_tentative_le IS NULL OR c.derniere_tentative_le <= ?)
                ORDER BY c.derniere_tentative_le ASC, c.id ASC LIMIT ' . $limit,
                [gmdate('Y-m-d H:i:s', time() - 1800)],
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
        ): array {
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
}

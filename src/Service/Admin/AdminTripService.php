<?php

namespace App\Service\Admin;

use App\Service\Covoiturage\RideHistory;
use App\Service\Covoiturage\RideService;
use App\Service\Notification\NotificationService;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use App\Service\Persistence\OrmStore;

/** Protège les participants lors des modifications administratives des trajets. */
final class AdminTripService
{
    private const PAGE_SIZE = 50;
    private readonly Connection $connection;

    public function __construct(
        private readonly OrmStore $orm,
        private readonly NotificationService $notifications,
        private readonly RideService $rides,
        private readonly RideHistory $history,
    ) {
        $this->connection = $orm->connection();
    }

    public function trips(string $date, string $direction, string $status, int $page): array
    {
        $builder = $this->connection
            ->createQueryBuilder()
            ->select(
                't.id',
                'u.id AS conducteur_id',
                '(u.avatar IS NOT NULL) AS has_avatar',
                't.date_locale',
                't.sens',
                't.heure_depart',
                't.capacite',
                't.statut',
                "CONCAT(u.prenom, ' ', u.nom) AS conducteur",
                "(SELECT COUNT(*) FROM reservation r WHERE r.trajet_id = t.id AND r.statut IN ('active', 'invitee')) AS places_occupees",
            )
            ->from('trajet', 't')
            ->innerJoin('t', 'utilisateur', 'u', 'u.id = t.conducteur_id')
            ->orderBy('t.date_locale', 'DESC')
            ->addOrderBy('t.heure_depart')
            ->addOrderBy('t.id');

        $cutoff = $this->history->globalCutoff();
        if ($cutoff !== '') {
            $builder
                ->andWhere(
                    '(t.date_locale > :cutoff_date OR (t.date_locale = :cutoff_date AND t.heure_depart > :cutoff_time))',
                )
                ->setParameter('cutoff_date', substr($cutoff, 0, 10))
                ->setParameter('cutoff_time', substr($cutoff, 11));
        }

        foreach (['date_locale' => $date, 'sens' => $direction, 'statut' => $status] as $column => $value) {
            if ($value !== '') {
                $builder->andWhere('t.' . $column . ' = :' . $column)->setParameter($column, $value);
            }
        }

        $actions = $this->connection->fetchAssociative(
            "SELECT EXISTS (SELECT 1 FROM trajet) AS can_delete,
                    EXISTS (SELECT 1 FROM trajet
                            WHERE TIMESTAMP(date_locale, heure_depart) > ?
                              AND TIMESTAMP(date_locale, heure_depart) <= ?) AS can_clean",
            [$cutoff ?: '1000-01-01 00:00:00', $this->rides->now()->format('Y-m-d H:i:s')],
        );

        return $this->paginate($builder, $page) + ['actions' => $actions];
    }

    public function cleanHistory(): void
    {
        $this->history->cleanGlobally($this->rides->now());
    }

    public function deleteAllTrips(): int
    {
        return $this->orm->transactionalWithRetry(static function (Connection $db): int {
            $lastId = $db->fetchOne('SELECT MAX(id) FROM trajet');
            if ($lastId === null || $lastId === false) {
                return 0;
            }

            // Fige le périmètre et bloque les réservations concurrentes avant la suppression.
            $db->executeQuery('SELECT id FROM trajet WHERE id <= ? ORDER BY id FOR UPDATE', [$lastId])->free();
            $db->executeStatement('DELETE FROM reservation WHERE trajet_id <= ?', [$lastId]);

            return $db->executeStatement('DELETE FROM trajet WHERE id <= ?', [$lastId]);
        });
    }

    public function crew(int $id): ?array
    {
        $trip = $this->connection->fetchAssociative(
            <<<'SQL'
            SELECT t.id, u.id AS conducteur_id, (u.avatar IS NOT NULL) AS has_avatar, t.date_locale, t.sens, t.heure_depart, t.capacite, t.statut,
                   paired.id AS associated_id,
                   CASE WHEN paired.statut = 'ouvert' THEN paired.heure_depart END AS associated_time,
                   CASE WHEN paired.statut = 'ouvert' THEN paired.date_locale END AS associated_date,
                   CONCAT(u.prenom, ' ', u.nom) AS conducteur
            FROM trajet t
            LEFT JOIN trajet paired ON paired.groupe_aller_retour = t.groupe_aller_retour AND paired.id <> t.id
            INNER JOIN utilisateur u ON u.id = t.conducteur_id
            WHERE t.id = ?
            SQL
            ,
            [$id],
        );

        if ($trip === false) {
            return null;
        }

        return [
            'trip' => $trip,
            'passengers' => $this->connection->fetchAllAssociative(
                <<<'SQL'
                SELECT u.id AS utilisateur_id, (u.avatar IS NOT NULL) AS has_avatar, CONCAT(u.prenom, ' ', u.nom) AS passager, r.statut
                FROM reservation r
                INNER JOIN utilisateur u ON u.id = r.passager_id
                WHERE r.trajet_id = ?
                ORDER BY u.nom, u.prenom, r.id
                SQL
                ,
                [$id],
            ),
        ];
    }

    public function cancelTrip(int $id): bool
    {
        $driver = $this->connection->fetchOne('SELECT conducteur_id FROM trajet WHERE id = ?', [$id]);
        if ($driver === false) {
            throw new AdminOperationException('Ce trajet est introuvable.');
        }
        $participants = RideService::participantIds($this->connection, $id, (int) $driver);
        try {
            return $this->orm->transactionalWithRetry(function (Connection $connection) use ($id, $participants): bool {
                // Les mutations de trajets prennent les verrous utilisateurs avant le trajet.
                foreach ($participants as $participant) {
                    $connection->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$participant]);
                }
                $trip = $connection->fetchAssociative(
                    'SELECT conducteur_id, date_locale, sens, heure_depart, statut FROM trajet WHERE id = ? FOR UPDATE',
                    [$id],
                );
                if ($trip === false) {
                    throw new AdminOperationException('Ce trajet est introuvable.');
                }
                if ($trip['statut'] === 'annule') {
                    return false;
                }

                $recipients = RideService::participantIds($connection, $id, (int) $trip['conducteur_id'], true);
                if ($participants !== $recipients) {
                    throw new AdminOperationException(
                        'Les participants ont changé. Rechargez le trajet avant de l’annuler.',
                    );
                }

                $this->orm->update('trajet', ['statut' => 'annule'], ['id' => $id]);
                foreach (['active', 'invitee'] as $status) {
                    $this->orm->update(
                        'reservation',
                        ['statut' => 'annulee', 'annule_le' => gmdate('Y-m-d H:i:s')],
                        ['trajet_id' => $id, 'statut' => $status],
                    );
                }

                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $trip['date_locale']);
                $message = sprintf(
                    'Le trajet %s du %s à %s a été annulé par l’administration.',
                    $trip['sens'],
                    $date->format('d/m/Y'),
                    substr($trip['heure_depart'], 0, 5),
                );
                foreach ($recipients as $recipient) {
                    $this->notifications->publish($recipient, 'trajet_annule', $message, sendEmail: true, rideId: $id);
                }

                return true;
            });
        } catch (RetryableException $error) {
            throw new AdminOperationException('Le trajet est momentanément occupé. Réessayez.', 0, $error);
        }
    }

    public function editTrip(int $id, string $date, string $direction, string $time, int $capacity): bool
    {
        try {
            return $this->rides->edit($id, $date, $direction, $time, $capacity);
        } catch (\DomainException | RetryableException $error) {
            throw new AdminOperationException(
                $error instanceof \DomainException
                    ? $error->getMessage()
                    : 'Le trajet est momentanément occupé. Réessayez.',
                0,
                $error,
            );
        }
    }

    public function deleteTrip(int $id): void
    {
        $this->orm->transactional(function (Connection $db) use ($id): void {
            $status = $db->fetchOne('SELECT statut FROM trajet WHERE id = ? FOR UPDATE', [$id]);
            if ($status !== 'annule') {
                throw new AdminOperationException('Annulez le trajet avant de le supprimer.');
            }
            $this->orm->delete('reservation', ['trajet_id' => $id]);
            $this->orm->delete('trajet', ['id' => $id]);
        });
    }

    private function paginate(\Doctrine\DBAL\Query\QueryBuilder $builder, int $page): array
    {
        $rows = $builder
            ->setFirstResult(($page - 1) * self::PAGE_SIZE)
            ->setMaxResults(self::PAGE_SIZE + 1)
            ->fetchAllAssociative();

        return [
            'rows' => array_slice($rows, 0, self::PAGE_SIZE),
            'page' => $page,
            'more' => count($rows) > self::PAGE_SIZE,
        ];
    }
}

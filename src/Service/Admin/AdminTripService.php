<?php

namespace App\Service\Admin;

use App\Service\Covoiturage\RideService;
use App\Service\Notification\NotificationService;
use App\Service\Notification\UniShareMailer;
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
        private readonly ?UniShareMailer $mail = null,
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
                "(SELECT COUNT(*) FROM reservation r WHERE r.trajet_id = t.id AND r.statut = 'active') AS places_occupees",
            )
            ->from('trajet', 't')
            ->innerJoin('t', 'utilisateur', 'u', 'u.id = t.conducteur_id')
            ->orderBy('t.date_locale', 'DESC')
            ->addOrderBy('t.heure_depart')
            ->addOrderBy('t.id');

        foreach (['date_locale' => $date, 'sens' => $direction, 'statut' => $status] as $column => $value) {
            if ($value !== '') {
                $builder->andWhere('t.' . $column . ' = :' . $column)->setParameter($column, $value);
            }
        }

        return $this->paginate($builder, $page);
    }

    public function crew(int $id): ?array
    {
        $trip = $this->connection->fetchAssociative(
            <<<'SQL'
            SELECT t.id, u.id AS conducteur_id, (u.avatar IS NOT NULL) AS has_avatar, t.date_locale, t.sens, t.heure_depart, t.capacite, t.statut,
                   CONCAT(u.prenom, ' ', u.nom) AS conducteur
            FROM trajet t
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
            $result = $this->orm->transactionalWithRetry(function (Connection $connection) use (
                $id,
                $participants,
            ): ?array {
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
                    return null;
                }

                $recipients = RideService::participantIds($connection, $id, (int) $trip['conducteur_id'], true);
                if ($participants !== $recipients) {
                    throw new AdminOperationException(
                        'Les participants ont changé. Rechargez le trajet avant de l’annuler.',
                    );
                }

                $this->orm->update('trajet', ['statut' => 'annule'], ['id' => $id]);
                $this->orm->update(
                    'reservation',
                    ['statut' => 'annulee', 'annule_le' => gmdate('Y-m-d H:i:s')],
                    ['trajet_id' => $id, 'statut' => 'active'],
                );

                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $trip['date_locale']);
                $message = sprintf(
                    'Le trajet %s du %s à %s a été annulé par l’administration.',
                    $trip['sens'],
                    $date->format('d/m/Y'),
                    substr($trip['heure_depart'], 0, 5),
                );
                foreach ($recipients as $recipient) {
                    $this->notifications->publish($recipient, 'trajet_annule', $message);
                }

                return [$recipients, $message];
            });
        } catch (RetryableException $error) {
            throw new AdminOperationException('Le trajet est momentanément occupé. Réessayez.', 0, $error);
        }
        if ($result === null) {
            return false;
        }

        [$recipients, $message] = $result;
        $this->sendParticipants($recipients, $message);

        return true;
    }

    public function editTrip(int $id, string $date, string $direction, string $time, int $capacity): void
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (
            !$parsed ||
            $parsed->format('Y-m-d') !== $date ||
            !in_array($direction, ['aller', 'retour'], true) ||
            preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time) !== 1 ||
            $capacity < 1 ||
            $capacity > 8
        ) {
            throw new AdminOperationException('Vérifiez la date, le sens, l’heure et le nombre de places (1 à 8).');
        }
        $departure = RideService::departure($date, $time);
        if ($departure === null) {
            throw new AdminOperationException('La date et l’heure de départ sont invalides.');
        }
        $snapshot = $this->orm->one('trajet', ['id' => $id]);
        if (!$snapshot) {
            throw new AdminOperationException('Ce trajet est introuvable.');
        }
        $participantIds = RideService::participantIds($this->connection, $id, (int) $snapshot['conducteur_id']);
        $result = $this->orm->transactional(function (Connection $db) use (
            $id,
            $date,
            $direction,
            $time,
            $capacity,
            $participantIds,
            $departure,
            $snapshot,
        ): array {
            foreach ($participantIds as $userId) {
                $db->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$userId]);
            }
            $linked = $db->fetchAllAssociative(
                'SELECT * FROM trajet WHERE id = ? OR groupe_aller_retour = ? ORDER BY id FOR UPDATE',
                [$id, $snapshot['groupe_aller_retour']],
            );
            $trip = null;
            foreach ($linked as $candidate) {
                if ((int) $candidate['id'] === $id) {
                    $trip = $candidate;
                }
            }
            if (!$trip || $trip['statut'] !== 'ouvert') {
                throw new AdminOperationException('Seul un trajet ouvert peut être modifié.');
            }
            foreach ($linked as $partner) {
                if ((int) $partner['id'] === $id) {
                    continue;
                }
                if (
                    $date !== $partner['date_locale'] ||
                    $direction === $partner['sens'] ||
                    ($direction === 'aller'
                        ? $time >= substr($partner['heure_depart'], 0, 5)
                        : $time <= substr($partner['heure_depart'], 0, 5))
                ) {
                    throw new AdminOperationException(
                        'Les trajets liés doivent garder la même date, des sens opposés et un retour après l’aller.',
                    );
                }
            }
            if ($departure <= new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris'))) {
                throw new AdminOperationException('Choisissez un départ à venir.');
            }
            $passengers = $db->fetchFirstColumn(
                "SELECT passager_id FROM reservation WHERE trajet_id = ? AND statut = 'active' ORDER BY passager_id FOR UPDATE",
                [$id],
            );
            if (count($passengers) > $capacity) {
                throw new AdminOperationException('La capacité doit couvrir les places déjà réservées.');
            }
            $recipients = array_values(
                array_unique([(int) $trip['conducteur_id'], ...array_map('intval', $passengers)]),
            );
            sort($recipients);
            if ($recipients !== $participantIds) {
                throw new AdminOperationException(
                    'Les participants ont changé. Rechargez le trajet avant de le modifier.',
                );
            }
            foreach ($recipients as $userId) {
                $conflict = $db->fetchOne(
                    "SELECT t.id FROM trajet t
                     LEFT JOIN reservation r ON r.trajet_id = t.id AND r.passager_id = ? AND r.statut = 'active'
                     WHERE t.id <> ? AND t.date_locale = ? AND t.sens = ? AND t.statut = 'ouvert'
                       AND (t.conducteur_id = ? OR r.id IS NOT NULL) LIMIT 1",
                    [$userId, $id, $date, $direction, $userId],
                );
                if ($conflict !== false) {
                    throw new AdminOperationException(
                        'Un participant a déjà un covoiturage pour cette date et ce sens.',
                    );
                }
                if (
                    $date !== $trip['date_locale'] &&
                    !$db->fetchOne(
                        'SELECT c.id FROM creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id WHERE a.utilisateur_id = ? AND c.date_locale = ? LIMIT 1 FOR UPDATE',
                        [$userId, $date],
                    )
                ) {
                    throw new AdminOperationException(
                        'Chaque participant doit avoir un créneau ADE à Haguenau à la nouvelle date.',
                    );
                }
            }
            if ($departure <= new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris'))) {
                throw new AdminOperationException('Choisissez un départ à venir.');
            }
            $this->orm->update(
                'trajet',
                ['date_locale' => $date, 'sens' => $direction, 'heure_depart' => $time, 'capacite' => $capacity],
                ['id' => $id],
            );
            $message = sprintf(
                'Le trajet %s du %s à %s (%d places) a été modifié par l’administration : trajet %s du %s à %s (%d places).',
                $trip['sens'],
                (new \DateTimeImmutable($trip['date_locale']))->format('d/m/Y'),
                substr($trip['heure_depart'], 0, 5),
                $trip['capacite'],
                $direction,
                (new \DateTimeImmutable($date))->format('d/m/Y'),
                $time,
                $capacity,
            );
            foreach ($recipients as $userId) {
                $this->notifications->publish($userId, 'trajet_modifie', $message);
            }

            return [$recipients, $message];
        });
        $this->sendParticipants($result[0], $result[1]);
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

    private function sendParticipants(array $recipients, string $message): void
    {
        if ($this->mail === null) {
            return;
        }
        foreach (array_unique($recipients) as $recipient) {
            $user = $this->orm->one('utilisateur', ['id' => $recipient]);
            if (
                $user !== null &&
                $user['email_verifie_le'] !== null &&
                $user['notifications_email'] &&
                $user['suspendu_le'] === null
            ) {
                $this->mail->send($user['email'], 'Votre covoiturage UniShare', $message);
            }
        }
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

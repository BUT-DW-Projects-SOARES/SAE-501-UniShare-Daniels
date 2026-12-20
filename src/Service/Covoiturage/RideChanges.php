<?php

namespace App\Service\Covoiturage;

use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;
use App\Service\Notification\NotificationService;

final class RideChanges
{
    private readonly Connection $database;

    public function __construct(
        private readonly OrmStore $orm,
        private readonly NotificationService $notifications,
        private readonly RideTransaction $transactions,
        private readonly RideRules $rules,
    ) {
        $this->database = $orm->connection();
    }

    public function edit(
        int $id,
        string $date,
        string $direction,
        string $time,
        int $capacity,
        ?int $driverId = null,
    ): bool {
        if (
            !in_array($direction, ['aller', 'retour'], true) ||
            preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time) !== 1 ||
            $capacity < 1 ||
            $capacity > 8
        ) {
            throw new \DomainException('Vérifiez la date, le sens, l’heure et le nombre de places (1 à 8).');
        }
        $departure = RideRules::departure($date, $time);
        if ($departure === null) {
            throw new \DomainException('La date et l’heure de départ sont invalides.');
        }
        $snapshot = $this->orm->one('trajet', ['id' => $id]);
        if (!$snapshot) {
            throw new \DomainException('Ce trajet est introuvable.');
        }
        if ($driverId !== null && (int) $snapshot['conducteur_id'] !== $driverId) {
            throw new \DomainException('Seul le conducteur peut modifier ce trajet.');
        }
        $participantIds = self::participantIds($this->database, $id, (int) $snapshot['conducteur_id']);
        return $this->transactions->transactional(function (Connection $db) use (
            $id,
            $date,
            $direction,
            $time,
            $capacity,
            $participantIds,
            $departure,
            $snapshot,
            $driverId,
        ): bool {
            $this->lockParticipants($db, $participantIds, $driverId);
            $linked = $db->fetchAllAssociative(
                'SELECT * FROM trajet WHERE id = ? OR groupe_aller_retour = ? ORDER BY id FOR UPDATE',
                [$id, $snapshot['groupe_aller_retour']],
            );
            $trip = $this->editableTrip($linked, $id, $driverId);
            self::validateRoundTrip($linked, $id, $date, $direction, $time);
            if ($departure <= $this->rules->now()) {
                throw new \DomainException('Choisissez un départ à venir.');
            }
            $recipients = $this->reservationRecipients($db, $id, $trip, $participantIds, $capacity);
            $this->checkConflicts($recipients, $direction, $date, $id);
            // Le départ peut être passé pendant les contrôles sous verrou.
            if ($departure <= $this->rules->now()) {
                throw new \DomainException('Choisissez un départ à venir.');
            }
            if (
                $date === $trip['date_locale'] &&
                $direction === $trip['sens'] &&
                $time === substr($trip['heure_depart'], 0, 5) &&
                $capacity === (int) $trip['capacite']
            ) {
                return false;
            }
            $this->orm->update(
                'trajet',
                ['date_locale' => $date, 'sens' => $direction, 'heure_depart' => $time, 'capacite' => $capacity],
                ['id' => $id],
            );
            $this->notifyChange($recipients, $trip, $id, $driverId, $date, $direction, $time, $capacity);

            return true;
        });
    }

    private function lockParticipants(Connection $db, array $participantIds, ?int $driverId): void
    {
        foreach ($participantIds as $userId) {
            if ($userId === $driverId) {
                $this->transactions->lockUser($userId);
            } else {
                $db->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$userId]);
            }
        }
    }

    private function editableTrip(array $linked, int $id, ?int $driverId): array
    {
        $trip = null;
        foreach ($linked as $candidate) {
            if ((int) $candidate['id'] === $id) {
                $trip = $candidate;
            }
        }
        if (!$trip || $trip['statut'] !== 'ouvert') {
            throw new \DomainException('Seul un trajet ouvert peut être modifié.');
        }
        if ($driverId !== null) {
            if ((int) $trip['conducteur_id'] !== $driverId) {
                throw new \DomainException('Seul le conducteur peut modifier ce trajet.');
            }
            $this->rules->ensureFuture($trip['date_locale'], $trip['heure_depart']);
        }

        return $trip;
    }

    private static function validateRoundTrip(
        array $linked,
        int $id,
        string $date,
        string $direction,
        string $time,
    ): void {
        foreach ($linked as $partner) {
            if ((int) $partner['id'] === $id) {
                continue;
            }
            if (
                $date !== $partner['date_locale'] ||
                $direction === $partner['sens'] ||
                ($partner['statut'] !== 'annule' &&
                    ($direction === 'aller'
                        ? $time >= substr($partner['heure_depart'], 0, 5)
                        : $time <= substr($partner['heure_depart'], 0, 5)))
            ) {
                throw new \DomainException(
                    $partner['statut'] === 'annule'
                        ? 'Les trajets liés doivent garder la même date et des sens opposés.'
                        : 'Les trajets liés doivent garder la même date, des sens opposés et un retour après l’aller.',
                );
            }
        }
    }

    private function reservationRecipients(
        Connection $db,
        int $id,
        array $trip,
        array $participantIds,
        int $capacity,
    ): array {
        $reservations = $db->fetchAllAssociative(
            "SELECT passager_id, statut FROM reservation WHERE trajet_id = ? AND statut IN ('active', 'invitee')
             ORDER BY passager_id FOR UPDATE",
            [$id],
        );
        $recipients = [
            (int) $trip['conducteur_id'],
            ...array_map('intval', array_column($reservations, 'passager_id')),
        ];
        $recipients = array_values(array_unique($recipients));
        sort($recipients, SORT_NUMERIC);
        // Si la liste a changé depuis la première lecture, les verrous peuvent manquer pour un nouveau passager.
        if ($recipients !== $participantIds) {
            throw new \DomainException('Les participants ont changé. Rechargez le trajet avant de le modifier.');
        }
        if (!$this->rules->isUpcoming($trip['date_locale'], $trip['heure_depart'])) {
            $this->orm->update(
                'reservation',
                ['statut' => 'annulee', 'annule_le' => gmdate('Y-m-d H:i:s')],
                ['trajet_id' => $id, 'statut' => 'invitee'],
            );
            $reservations = array_filter($reservations, static fn(array $row): bool => $row['statut'] === 'active');
            $recipients = [
                (int) $trip['conducteur_id'],
                ...array_map('intval', array_column($reservations, 'passager_id')),
            ];
        }
        if (count($reservations) > $capacity) {
            throw new \DomainException('La capacité doit couvrir les places déjà réservées.');
        }

        return $recipients;
    }

    private function checkConflicts(array $recipients, string $direction, string $date, int $id): void
    {
        foreach ($recipients as $userId) {
            if (in_array($direction, $this->rules->engagedDirections($userId, $date, $id), true)) {
                throw new \DomainException('Un participant a déjà un covoiturage pour cette date et ce sens.');
            }
        }
    }

    private function notifyChange(
        array $recipients,
        array $trip,
        int $id,
        ?int $driverId,
        string $date,
        string $direction,
        string $time,
        int $capacity,
    ): void {
        $message = sprintf(
            'Le trajet %s du %s à %s (%d places) a été modifié par %s : trajet %s du %s à %s (%d places).',
            $trip['sens'],
            (new \DateTimeImmutable($trip['date_locale']))->format('d/m/Y'),
            substr($trip['heure_depart'], 0, 5),
            $trip['capacite'],
            $driverId === null ? 'l’administration' : 'le conducteur',
            $direction,
            (new \DateTimeImmutable($date))->format('d/m/Y'),
            $time,
            $capacity,
        );
        foreach ($recipients as $userId) {
            $this->notifications->publish($userId, 'trajet_modifie', $message, $driverId, sendEmail: true, rideId: $id);
        }
    }

    public function cancel(int $userId, int $tripId): bool
    {
        $driver = $this->database->fetchOne('SELECT conducteur_id FROM trajet WHERE id = ?', [$tripId]);
        if ($driver === false) {
            throw new \DomainException('Ce trajet est introuvable.');
        }
        if ((int) $driver !== $userId) {
            throw new \DomainException('Seul le conducteur peut annuler ce trajet.');
        }
        $participants = self::participantIds($this->database, $tripId, $userId);
        return $this->transactions->transactional(function (Connection $db) use (
            $userId,
            $tripId,
            $participants,
        ): bool {
            foreach ($participants as $participant) {
                if ($participant === $userId) {
                    $this->transactions->lockUser($userId);
                } else {
                    $db->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$participant]);
                }
            }
            $trip = $this->transactions->lockTrip($tripId);
            if ((int) $trip['conducteur_id'] !== $userId) {
                throw new \DomainException('Seul le conducteur peut annuler ce trajet.');
            }
            if ($trip['statut'] === 'annule') {
                return false;
            }
            $this->rules->ensureFuture($trip['date_locale'], $trip['heure_depart']);
            $recipients = self::participantIds($db, $tripId, $userId, true);
            if ($recipients !== $participants) {
                throw new \DomainException('Les participants ont changé. Rechargez le trajet avant de l’annuler.');
            }
            $this->orm->update('trajet', ['statut' => 'annule'], ['id' => $tripId]);
            foreach (['active', 'invitee'] as $status) {
                $this->orm->update(
                    'reservation',
                    ['statut' => 'annulee', 'annule_le' => gmdate('Y-m-d H:i:s')],
                    ['trajet_id' => $tripId, 'statut' => $status],
                );
            }
            $actor = $this->orm->one('utilisateur', ['id' => $userId]);
            $message = sprintf(
                '%s %s a annulé le trajet %s du %s à %s.',
                $actor['prenom'],
                $actor['nom'],
                $trip['sens'],
                $trip['date_locale'],
                substr($trip['heure_depart'], 0, 5),
            );
            foreach ($recipients as $recipient) {
                $this->notifications->publish(
                    $recipient,
                    'trajet_annule',
                    $message,
                    $userId,
                    sendEmail: true,
                    rideId: $tripId,
                );
            }

            return true;
        });
    }

    /** @return list<int> */
    public static function participantIds(Connection $db, int $id, int $driver, bool $lock = false): array
    {
        $passengers = $db->fetchFirstColumn(
            "SELECT passager_id FROM reservation WHERE trajet_id = ? AND statut IN ('active', 'invitee')" .
                ($lock ? ' FOR UPDATE' : ''),
            [$id],
        );
        $ids = array_values(array_unique([$driver, ...array_map('intval', $passengers)]));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }
}

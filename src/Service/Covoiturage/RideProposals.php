<?php

namespace App\Service\Covoiturage;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;
use App\Service\Notification\NotificationService;

final class RideProposals
{
    public function __construct(
        private readonly OrmStore $orm,
        private readonly NotificationService $notifications,
        private readonly RideTransaction $transactions,
        private readonly RideRules $rules,
        private readonly RidePresence $presence,
    ) {}

    /** @param list<mixed> $invitees
     * @return list<int> */
    private function lockProposalUsers(
        int $driver,
        array $invitees,
        int $capacity,
        string $date,
        array $directions,
        ?int $passenger = null,
    ): array {
        if (count($invitees) + ($passenger === null ? 0 : 1) > $capacity) {
            throw new \DomainException('Prévoyez une place pour chaque personne invitée.');
        }
        $ids = [];
        foreach ($invitees as $invitee) {
            $id = filter_var($invitee, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => 2147483647],
            ]);
            if ($id === false || $id === $driver || $id === $passenger || isset($ids[$id])) {
                throw new \DomainException('Vérifiez la liste des personnes invitées.');
            }
            $ids[$id] = $id;
        }
        $users = [$driver, ...array_values($ids)];
        if ($passenger !== null) {
            $users[] = $passenger;
        }
        sort($users, SORT_NUMERIC);
        foreach ($users as $user) {
            $this->transactions->lockUser($user);
        }
        foreach ($ids as $id) {
            if (
                !$this->presence->hasPresence($id, $date) ||
                array_intersect($directions, $this->rules->engagedDirections($id, $date))
            ) {
                throw new \DomainException('Un collègue sélectionné n’est plus disponible. Vérifiez vos invitations.');
            }
        }

        return array_values($ids);
    }

    private function sendInvitations(
        int $inviter,
        array $invitees,
        int $tripId,
        string $date,
        string $direction,
        string $time,
        string $recipient,
        string $note,
    ): void {
        if ($invitees === []) {
            return;
        }
        $actor = $this->orm->one('utilisateur', ['id' => $inviter]);
        $message = sprintf(
            '%s vous invite au trajet %s du %s à %s. Une place vous est gardée jusqu’au départ. Acceptez ou refusez dans Mes trajets.',
            RideCommunication::messageAuthor($actor, $recipient !== 'all' && $note !== '' ? 48 : 201),
            $direction,
            (new DateTimeImmutable($date))->format('d/m/Y'),
            $time,
        );
        foreach ($invitees as $id) {
            $this->orm->insert('reservation', [
                'trajet_id' => $tripId,
                'passager_id' => $id,
                'statut' => 'invitee',
                'reserve_le' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->notifications->publish(
                $id,
                'trajet_invitation',
                RideCommunication::withComment($message, (string) $id === $recipient ? $note : ''),
                $inviter,
                sendEmail: true,
                rideId: $tripId,
            );
        }
    }

    public function proposeAsPassenger(
        int $passenger,
        int $driver,
        string $date,
        string $direction,
        string $time,
        string $returnTime,
        int $capacity,
        array $invitees = [],
        string $note = '',
        string $recipient = 'all',
    ): void {
        if ($driver <= 0 || $driver === $passenger) {
            throw new \DomainException('Choisissez un autre membre comme conducteur.');
        }
        if ($capacity < 1 || $capacity > 8) {
            throw new \DomainException('Vérifiez le nombre de places (1 à 8).');
        }
        // Contrôler les horaires avant les recherches d'engagements, puis à nouveau lors de la publication.
        $this->rules->ensureFuture($date, $time);
        if ($direction === 'aller_retour') {
            $this->rules->ensureFuture($date, $returnTime);
        }
        $note = RideCommunication::normalizeComment($note);
        $this->transactions->transactional(function () use (
            $passenger,
            $driver,
            $date,
            $direction,
            $time,
            $returnTime,
            $capacity,
            $invitees,
            $note,
            $recipient,
        ): void {
            $legs = $direction === 'aller_retour' ? ['aller' => $time, 'retour' => $returnTime] : [$direction => $time];
            $invitees = $this->lockProposalUsers($driver, $invitees, $capacity, $date, array_keys($legs), $passenger);
            RideCommunication::validateRecipient($recipient, [$driver, ...$invitees]);
            // Seule la note collective peut rester sur la fiche. Le texte privé passe par la notification du destinataire.
            $sharedNote = $recipient === 'all' ? $note : '';
            foreach ($legs as $sense => $departure) {
                $this->rules->requireNoConflict($passenger, $date, (string) $sense);
            }
            $ids =
                $direction === 'aller_retour'
                    ? $this->proposeRoundTrip($driver, $date, $time, $returnTime, $capacity, note: $sharedNote)
                    : [$direction => $this->propose($driver, $date, $direction, $time, $capacity, note: $sharedNote)];
            $actor = $this->orm->one('utilisateur', ['id' => $passenger]);
            foreach ($ids as $sense => $tripId) {
                if ($sharedNote !== '') {
                    $this->orm->update('trajet', ['auteur_note_id' => $passenger], ['id' => $tripId]);
                }
                $this->orm->insert('reservation', [
                    'trajet_id' => $tripId,
                    'passager_id' => $passenger,
                    'statut' => 'active',
                    'reserve_le' => gmdate('Y-m-d H:i:s'),
                ]);
                $this->sendInvitations($passenger, $invitees, $tripId, $date, $sense, $legs[$sense], $recipient, $note);
                $this->notifications->publish(
                    $driver,
                    'trajet_conducteur',
                    RideCommunication::withComment(
                        sprintf(
                            '%s vous a désigné comme conducteur pour le trajet %s du %s à %s et a réservé une place. Modifiez ou annulez ce trajet dans Mes trajets.',
                            RideCommunication::messageAuthor(
                                $actor,
                                $recipient === (string) $driver && $note !== '' ? 35 : 201,
                            ),
                            $sense,
                            (new DateTimeImmutable($date))->format('d/m/Y'),
                            $legs[$sense],
                        ),
                        (string) $driver === $recipient ? $note : '',
                    ),
                    $passenger,
                    sendEmail: true,
                    rideId: $tripId,
                );
            }
        });
    }

    public function propose(
        int $userId,
        string $date,
        string $direction,
        string $time,
        int $capacity,
        array $invitees = [],
        string $note = '',
        string $recipient = 'all',
    ): int {
        if (
            !in_array($direction, ['aller', 'retour'], true) ||
            $capacity < 1 ||
            $capacity > 8 ||
            !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)
        ) {
            throw new \DomainException('Vérifiez le sens, l’heure et le nombre de places (1 à 8).');
        }
        $this->rules->ensureFuture($date, $time);
        $note = RideCommunication::normalizeComment($note);
        return $this->transactions->transactional(function (Connection $db) use (
            $userId,
            $date,
            $direction,
            $time,
            $capacity,
            $invitees,
            $note,
            $recipient,
        ): int {
            $invitees = $this->lockProposalUsers($userId, $invitees, $capacity, $date, [$direction]);
            RideCommunication::validateRecipient($recipient, $invitees);
            $this->rules->ensureFuture($date, $time);
            $this->rules->requireNoConflict($userId, $date, $direction);
            $this->rules->ensureFuture($date, $time);
            $entity = $this->orm->insert('trajet', [
                'conducteur_id' => $userId,
                'date_locale' => $date,
                'sens' => $direction,
                'heure_depart' => $time,
                'capacite' => $capacity,
                'note' => $recipient !== 'all' || $note === '' ? null : $note,
                'auteur_note_id' => $recipient !== 'all' || $note === '' ? null : $userId,
                'statut' => 'ouvert',
            ]);

            $id = (int) $this->orm->row($entity)['id'];
            $this->sendInvitations($userId, $invitees, $id, $date, $direction, $time, $recipient, $note);

            return $id;
        });
    }

    /** @return array{aller: int, retour: int} */
    public function proposeRoundTrip(
        int $userId,
        string $date,
        string $time,
        string $returnTime,
        int $capacity,
        array $invitees = [],
        string $note = '',
        string $recipient = 'all',
    ): array {
        if ($capacity < 1 || $capacity > 8 || strlen($time) !== 5 || strlen($returnTime) !== 5) {
            throw new \DomainException('Vérifiez les heures et le nombre de places (1 à 8).');
        }
        $this->rules->ensureFuture($date, $time);
        $this->rules->ensureFuture($date, $returnTime);
        if ($returnTime <= $time) {
            throw new \DomainException('Le retour doit partir après l’aller.');
        }

        $note = RideCommunication::normalizeComment($note);
        return $this->transactions->transactional(function (Connection $db) use (
            $userId,
            $date,
            $time,
            $returnTime,
            $capacity,
            $invitees,
            $note,
            $recipient,
        ): array {
            $invitees = $this->lockProposalUsers($userId, $invitees, $capacity, $date, ['aller', 'retour']);
            RideCommunication::validateRecipient($recipient, $invitees);
            $this->rules->ensureFuture($date, $time);
            $this->rules->requireNoConflict($userId, $date, 'aller');
            $this->rules->requireNoConflict($userId, $date, 'retour');
            $this->rules->ensureFuture($date, $time);
            $this->rules->ensureFuture($date, $returnTime);
            $group = bin2hex(random_bytes(16));
            $ids = [];
            foreach (['aller' => $time, 'retour' => $returnTime] as $direction => $departure) {
                $this->rules->ensureFuture($date, $time);
                $this->rules->ensureFuture($date, $returnTime);
                $entity = $this->orm->insert('trajet', [
                    'conducteur_id' => $userId,
                    'date_locale' => $date,
                    'sens' => $direction,
                    'heure_depart' => $departure,
                    'capacite' => $capacity,
                    'note' => $recipient !== 'all' || $note === '' ? null : $note,
                    'auteur_note_id' => $recipient !== 'all' || $note === '' ? null : $userId,
                    'statut' => 'ouvert',
                    'groupe_aller_retour' => $group,
                ]);
                $ids[$direction] = (int) $this->orm->row($entity)['id'];
                $this->sendInvitations(
                    $userId,
                    $invitees,
                    $ids[$direction],
                    $date,
                    $direction,
                    $departure,
                    $recipient,
                    $note,
                );
            }

            return $ids;
        });
    }
}

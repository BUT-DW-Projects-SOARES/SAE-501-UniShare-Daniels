<?php

namespace App\Service\Covoiturage;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;
use App\Service\Notification\NotificationService;

final class RideReservations
{
    private readonly Connection $database;

    public function __construct(
        private readonly OrmStore $orm,
        private readonly NotificationService $notifications,
        private readonly RideTransaction $transactions,
        private readonly RideRules $rules,
        private readonly RideCommunication $messages,
    ) {
        $this->database = $orm->connection();
    }

    public function joinProposal(
        int $userId,
        int $tripId,
        string $direction,
        string $comment,
        string $recipient = 'all',
        ?array $expectedTrips = null,
    ): bool {
        $directions = match ($direction) {
            'aller', 'retour' => [$direction],
            'aller_retour' => ['aller', 'retour'],
            default => throw new \DomainException('Choisissez l’aller, le retour ou les deux.'),
        };
        $anchor = $this->database->fetchAssociative('SELECT conducteur_id, date_locale FROM trajet WHERE id = ?', [
            $tripId,
        ]);
        if (!$anchor || (int) $anchor['conducteur_id'] === $userId) {
            throw new \DomainException('Ce covoiturage n’est pas disponible.');
        }
        $driver = (int) $anchor['conducteur_id'];
        return $this->transactions->transactional(function (Connection $db) use (
            $userId,
            $tripId,
            $directions,
            $expectedTrips,
            $comment,
            $recipient,
            $driver,
            $anchor,
        ): bool {
            // Verrouiller les comptes dans le même ordre avant les deux sens du trajet.
            $users = [$driver, $userId];
            sort($users, SORT_NUMERIC);
            foreach ($users as $user) {
                $this->transactions->lockUser($user);
            }
            $trips = $db->fetchAllAssociative(
                "SELECT id, sens FROM trajet WHERE conducteur_id = ? AND date_locale = ? AND statut = 'ouvert'
                 ORDER BY id FOR UPDATE",
                [$driver, $anchor['date_locale']],
            );
            if (!in_array($tripId, array_map('intval', array_column($trips, 'id')), true)) {
                throw new \DomainException('Ce covoiturage a changé. Rechargez le calendrier.');
            }
            $selected = array_filter(
                $trips,
                static fn(array $trip): bool => in_array($trip['sens'], $directions, true),
            );
            if (
                count($selected) !== count($directions) ||
                count(array_unique(array_column($selected, 'sens'))) !== count($directions)
            ) {
                throw new \DomainException('Le sens sélectionné n’est plus disponible.');
            }
            if ($expectedTrips !== null) {
                foreach ($selected as $trip) {
                    $expected = $expectedTrips[$trip['sens']] ?? null;
                    if (!is_scalar($expected) || (string) $expected !== (string) $trip['id']) {
                        throw new \DomainException('Ce covoiturage a changé. Rechargez le calendrier.');
                    }
                }
            }
            $changed = false;
            foreach ($selected as $trip) {
                $changed =
                    $this->changeReservation($userId, (int) $trip['id'], true, $comment, recipient: $recipient) ||
                    $changed;
            }

            return $changed;
        });
    }

    public function changeReservation(
        int $userId,
        int $tripId,
        bool $join,
        string $comment = '',
        bool $invitation = false,
        string $recipient = 'all',
    ): bool {
        $comment = $join ? RideCommunication::normalizeComment($comment) : '';
        $driver = $this->database->fetchOne('SELECT conducteur_id FROM trajet WHERE id = ?', [$tripId]);
        if ($driver === false) {
            throw new \DomainException('Ce trajet est introuvable.');
        }
        $driver = (int) $driver;
        if ($driver === $userId) {
            throw new \DomainException('Vous conduisez ce trajet.');
        }
        $confirmed = $comment === '' ? [$driver] : $this->messages->confirmedParticipants($tripId, $driver);
        $participants = array_unique([...$confirmed, $userId]);
        sort($participants);
        return $this->transactions->transactional(function (Connection $db) use (
            $userId,
            $tripId,
            $join,
            $driver,
            $participants,
            $confirmed,
            $comment,
            $invitation,
            $recipient,
        ): bool {
            foreach ($participants as $participant) {
                if ($participant !== $driver) {
                    $this->transactions->lockUser($participant);
                } else {
                    $db->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$driver]);
                }
            }
            $trip = $this->transactions->lockTrip($tripId);
            $this->rules->ensureFuture($trip['date_locale'], $trip['heure_depart']);
            if ((int) $trip['conducteur_id'] !== $driver) {
                throw new \DomainException('Le conducteur a changé. Rechargez le trajet.');
            }
            if ($trip['statut'] !== 'ouvert') {
                throw new \DomainException('Ce trajet a été annulé.');
            }
            // Une réservation concurrente ne doit pas élargir les destinataires du message.
            if ($comment !== '' && $confirmed !== $this->messages->confirmedParticipants($tripId, $driver, true)) {
                throw new \DomainException('Les participants ont changé. Rechargez le trajet.');
            }
            if ($comment !== '') {
                RideCommunication::validateRecipient($recipient, array_diff($confirmed, [$userId]));
            }
            $reservation = $db->fetchAssociative(
                'SELECT id, statut FROM reservation WHERE trajet_id = ? AND passager_id = ? FOR UPDATE',
                [$tripId, $userId],
            );
            $pending = ($reservation['statut'] ?? null) === 'invitee';
            if ($invitation && !$pending) {
                return false;
            }
            if (!$invitation && $pending) {
                throw new \DomainException('Répondez à votre invitation depuis Mes trajets.');
            }
            if (!$invitation && ($reservation && $reservation['statut'] === 'active') === $join) {
                return false;
            }
            if ($join) {
                if (
                    !$db->fetchOne(
                        'SELECT id FROM utilisateur WHERE id = ? AND email_verifie_le IS NOT NULL
                     AND approuve_le IS NOT NULL AND suspendu_le IS NULL AND anonymise_le IS NULL',
                        [$trip['conducteur_id']],
                    )
                ) {
                    throw new \DomainException('Le compte du conducteur n’est plus actif.');
                }
                // Une invitation occupe déjà une place et engage ce sens. Son acceptation conserve cette même réservation.
                if (!$invitation) {
                    $this->rules->requireNoConflict($userId, $trip['date_locale'], $trip['sens']);
                    $count = (int) $db->fetchOne(
                        "SELECT COUNT(*) FROM reservation WHERE trajet_id = ? AND statut IN ('active', 'invitee')",
                        [$tripId],
                    );
                    if ($count >= (int) $trip['capacite']) {
                        throw new \DomainException('Toutes les places sont réservées.');
                    }
                }
                $this->orm->save(
                    'reservation',
                    ['trajet_id' => $tripId, 'passager_id' => $userId],
                    ['statut' => 'active', 'reserve_le' => gmdate('Y-m-d H:i:s'), 'annule_le' => null],
                );
            } else {
                $this->orm->update(
                    'reservation',
                    ['statut' => $invitation ? 'refusee' : 'annulee', 'annule_le' => gmdate('Y-m-d H:i:s')],
                    ['id' => $reservation['id']],
                );
            }
            $actor = $this->orm->one('utilisateur', ['id' => $userId]);
            $name = RideCommunication::messageAuthor($actor);
            if ($invitation) {
                $message = sprintf(
                    '%s a %s l’invitation pour le trajet %s du %s à %s.',
                    $name,
                    $join ? 'accepté' : 'refusé',
                    $trip['sens'],
                    (new DateTimeImmutable($trip['date_locale']))->format('d/m/Y'),
                    substr($trip['heure_depart'], 0, 5),
                );
                $type = $join ? 'trajet_invitation_acceptee' : 'trajet_invitation_refusee';
            } else {
                $message = sprintf(
                    '%s %s le trajet %s du %s à %s.',
                    $name,
                    $join ? 'a rejoint' : 'a quitté',
                    $trip['sens'],
                    $trip['date_locale'],
                    substr($trip['heure_depart'], 0, 5),
                );
                $type = $join ? 'reservation' : 'reservation_annulee';
            }
            foreach (array_diff($confirmed, [$userId]) as $target) {
                $includeComment = $recipient === 'all' || (string) $target === $recipient;
                if (!$includeComment && $target !== $driver) {
                    continue;
                }
                $this->notifications->publish(
                    $target,
                    $type,
                    RideCommunication::withComment($message, $includeComment ? $comment : ''),
                    $userId,
                    sendEmail: true,
                    rideId: $tripId,
                );
            }
            if ($invitation) {
                return true;
            }
            $this->notifications->publish(
                $userId,
                $join ? 'reservation' : 'reservation_annulee',
                $message,
                $userId,
                sendEmail: true,
                sitePrefix: $join ? 'Votre place est réservée. ' : 'Votre réservation a été annulée. ',
                rideId: $tripId,
            );

            return true;
        });
    }
}

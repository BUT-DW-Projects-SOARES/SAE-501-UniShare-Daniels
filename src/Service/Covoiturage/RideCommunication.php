<?php

namespace App\Service\Covoiturage;

use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;
use App\Service\Notification\NotificationService;

final class RideCommunication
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

    public function confirmedParticipants(int $tripId, int $driver, bool $lock = false): array
    {
        $passengers = $this->database->fetchFirstColumn(
            "SELECT passager_id FROM reservation WHERE trajet_id = ? AND statut = 'active' ORDER BY passager_id" .
                ($lock ? ' FOR UPDATE' : ''),
            [$tripId],
        );

        return array_unique([$driver, ...array_map('intval', $passengers)]);
    }

    public static function validateRecipient(string $recipient, array $allowed): void
    {
        if ($recipient !== 'all' && !in_array($recipient, array_map('strval', $allowed), true)) {
            throw new \DomainException('Choisissez un destinataire disponible pour chaque sens sélectionné.');
        }
    }

    public static function messageAuthor(array $actor, int $limit = 100): string
    {
        $name = $actor['prenom'] . ' ' . $actor['nom'];
        return mb_strlen($name) > $limit ? mb_substr($name, 0, $limit - 3) . '...' : $name;
    }

    public static function withComment(string $message, string $comment): string
    {
        return $comment === '' ? $message : $message . ' Commentaire : ' . $comment;
    }

    public function contact(int $userId, int $tripId, string $comment, string $recipient = 'all'): void
    {
        $comment = self::normalizeComment($comment);
        if ($comment === '') {
            throw new \DomainException('Saisissez un message.');
        }
        $driver = (int) $this->database->fetchOne('SELECT conducteur_id FROM trajet WHERE id = ?', [$tripId]);
        if (!$driver) {
            throw new \DomainException('Trajet introuvable.');
        }

        $this->transactions->transactional(function (Connection $db) use (
            $userId,
            $tripId,
            $driver,
            $recipient,
            $comment,
        ): void {
            // Le groupe se limite aux participants confirmés de ce sens, même si le retour a le même conducteur.
            $confirmed = $this->confirmedParticipants($tripId, $driver);
            if (!in_array($userId, $confirmed, true)) {
                throw new \DomainException('Vous ne participez pas à ce trajet.');
            }
            $targets = array_filter(
                $confirmed,
                static fn(int $id): bool => $id !== $userId && ($recipient === 'all' || (string) $id === $recipient),
            );
            if (!$targets) {
                throw new \DomainException('Choisissez un destinataire confirmé pour ce trajet.');
            }
            $participants = [$userId, ...$targets];
            sort($participants, SORT_NUMERIC);
            foreach ($participants as $participant) {
                $this->transactions->lockUser($participant);
            }
            $trip = $this->transactions->lockTrip($tripId);
            if (
                (int) $trip['conducteur_id'] !== $driver ||
                $trip['statut'] !== 'ouvert' ||
                $confirmed !== $this->confirmedParticipants($tripId, $driver, true) ||
                !$this->rules->isUpcoming($trip['date_locale'], $trip['heure_depart'])
            ) {
                throw new \DomainException('Le trajet ou ses réservations ont changé. Vérifiez vos trajets.');
            }

            $actor = $this->orm->one('utilisateur', ['id' => $userId]);
            $message = sprintf(
                '%s vous écrit au sujet du trajet %s du %s à %s :',
                self::messageAuthor($actor),
                $trip['sens'],
                $trip['date_locale'],
                substr($trip['heure_depart'], 0, 5),
            );
            foreach ($targets as $target) {
                $this->notifications->publish(
                    $target,
                    'trajet_message',
                    $message . ' ' . $comment,
                    $userId,
                    sendEmail: true,
                    rideId: $tripId,
                );
            }
        });
    }

    public static function normalizeComment(string $comment): string
    {
        $comment = trim($comment);
        if (mb_strlen($comment) > 300 || preg_match('//u', $comment) !== 1) {
            throw new \DomainException('Le commentaire est limité à 300 caractères.');
        }
        return trim(preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $comment) ?? '');
    }
}

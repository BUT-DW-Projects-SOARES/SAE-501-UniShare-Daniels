<?php

namespace App\Service\Presence;

use App\Service\Persistence\OrmStore;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/** Ne conserve que le lieu choisi et l'expiration du signalement facultatif. */
final class IutPresence
{
    private const ACTIVE = 'email_verifie_le IS NOT NULL AND approuve_le IS NOT NULL AND suspendu_le IS NULL AND anonymise_le IS NULL';

    private const PLACES = [
        'iut' => ['latitude' => 48.8164, 'longitude' => 7.7868, 'label' => 'IUT de Haguenau'],
        'rotonde' => ['latitude' => 48.5912264325338, 'longitude' => 7.72610093327335, 'label' => 'Rotonde P+R'],
    ];

    public function __construct(private readonly OrmStore $orm) {}

    public static function label(mixed $lieu): string
    {
        return self::place($lieu)['label'];
    }

    private static function place(mixed $lieu): array
    {
        if (!is_string($lieu) || !isset(self::PLACES[$lieu])) {
            throw new \DomainException('Choisissez l’IUT de Haguenau ou Rotonde P+R pour signaler votre présence.');
        }
        return self::PLACES[$lieu];
    }

    public static function validatePosition(
        #[\SensitiveParameter] mixed $latitude,
        #[\SensitiveParameter] mixed $longitude,
        #[\SensitiveParameter] mixed $accuracy,
        mixed $lieu = 'iut',
    ): void {
        $place = self::place($lieu);
        foreach ([$latitude, $longitude, $accuracy] as $number) {
            if (
                (!is_int($number) && !is_float($number) && !is_string($number)) ||
                !is_numeric($number) ||
                !is_finite((float) $number)
            ) {
                throw new \DomainException('La position reçue est invalide. Réessayez depuis votre navigateur.');
            }
        }
        $latitude = (float) $latitude;
        $longitude = (float) $longitude;
        $accuracy = (float) $accuracy;
        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180 || $accuracy <= 0) {
            throw new \DomainException('La position reçue est invalide. Réessayez depuis votre navigateur.');
        }
        if ($accuracy > 100) {
            throw new \DomainException(
                'La position est trop imprécise. Rapprochez-vous d’une fenêtre ou réessayez à l’extérieur.',
            );
        }
        $a =
            sin(deg2rad($latitude - $place['latitude']) / 2) ** 2 +
            cos(deg2rad($place['latitude'])) *
                cos(deg2rad($latitude)) *
                sin(deg2rad($longitude - $place['longitude']) / 2) ** 2;
        $distance = 6371000 * 2 * asin(sqrt(min(1, max(0, $a))));
        if ($distance + $accuracy > 300) {
            throw new \DomainException(
                'Votre position ne permet pas de confirmer la proximité du lieu choisi. Réessayez sur place.',
            );
        }
    }

    public function confirm(
        int $id,
        #[\SensitiveParameter] mixed $latitude,
        #[\SensitiveParameter] mixed $longitude,
        #[\SensitiveParameter] mixed $accuracy,
        mixed $lieu = 'iut',
    ): DateTimeImmutable {
        self::validatePosition($latitude, $longitude, $accuracy, $lieu);
        return $this->orm->transactional(function (Connection $db) use ($id, $lieu): DateTimeImmutable {
            $this->requireActive($db, $id);
            $until = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+1 hour');
            $this->orm->update(
                'utilisateur',
                ['presence_iut_jusqua' => $until, 'presence_lieu' => $lieu],
                ['id' => $id],
            );
            return $until;
        });
    }

    public function revoke(int $id): void
    {
        $this->orm->transactional(function (Connection $db) use ($id): void {
            $this->requireActive($db, $id);
            $this->orm->update('utilisateur', ['presence_iut_jusqua' => null, 'presence_lieu' => null], ['id' => $id]);
        });
    }

    public function current(): array
    {
        $rows = $this->orm
            ->connection()
            ->fetchAllAssociative(
                'SELECT id, prenom, nom, (avatar IS NOT NULL) AS has_avatar, presence_iut_jusqua, presence_lieu FROM utilisateur WHERE ' .
                    self::ACTIVE .
                    ' AND presence_iut_jusqua > UTC_TIMESTAMP() ORDER BY nom, prenom, id',
            );
        $result = [];
        foreach ($rows as $row) {
            $until = new DateTimeImmutable($row['presence_iut_jusqua'], new DateTimeZone('UTC'));
            $result[(int) $row['id']] = [
                'id' => (int) $row['id'],
                'name' => $row['prenom'] . ' ' . $row['nom'],
                'has_avatar' => (bool) $row['has_avatar'],
                'until' => $until,
                'lieu' => $row['presence_lieu'] ?? 'iut',
                'label' => self::label($row['presence_lieu'] ?? 'iut'),
            ];
        }
        return $result;
    }

    private function requireActive(Connection $db, int $id): void
    {
        if (!$db->fetchOne('SELECT id FROM utilisateur WHERE id = ? AND ' . self::ACTIVE . ' FOR UPDATE', [$id])) {
            throw new \DomainException('Votre compte ne permet plus de signaler une présence. Reconnectez-vous.');
        }
    }
}

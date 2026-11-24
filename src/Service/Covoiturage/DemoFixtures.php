<?php

namespace App\Service\Covoiturage;

use Doctrine\DBAL\Connection;

/** Associe les notifications de démonstration à leur nettoyage. */
final class DemoFixtures
{
    public const TRIPS_KEY = 'demo_trajets';

    private const NOTIFICATION_PREFIX = 'demo_notification_';

    public static function markRideNotification(Connection $database, int $tripId, int $notificationId): void
    {
        $value = $database->fetchOne('SELECT valeur FROM parametre WHERE cle = ?', [self::TRIPS_KEY]);
        $ids = $value === false ? [] : json_decode($value, true);
        if (is_array($ids) && in_array($tripId, $ids, true)) {
            self::markNotification($database, $notificationId);
        }
    }

    public static function markNotification(Connection $database, int $id): void
    {
        $database->insert('parametre', ['cle' => self::NOTIFICATION_PREFIX . $id, 'valeur' => (string) $id]);
    }

    public static function removeNotifications(Connection $database): void
    {
        $database->executeStatement('DELETE n FROM notification n JOIN parametre p ON p.cle = CONCAT(?, n.id)', [
            self::NOTIFICATION_PREFIX,
        ]);
        $database->executeStatement('DELETE FROM parametre WHERE LEFT(cle, ?) = ?', [
            strlen(self::NOTIFICATION_PREFIX),
            self::NOTIFICATION_PREFIX,
        ]);
    }
}

<?php

namespace App\Service\Covoiturage;

use App\Service\Persistence\OrmStore;
use DateTimeImmutable;

/** Masque les anciens départs sans perdre les réservations utilisées pour les statistiques. */
final class RideHistory
{
    private const GLOBAL_CUTOFF = 'historique_trajets_masque_jusqua';

    public function __construct(private readonly OrmStore $orm) {}

    public function globalCutoff(): string
    {
        return (string) $this->orm
            ->connection()
            ->fetchOne('SELECT valeur FROM parametre WHERE cle = ?', [self::GLOBAL_CUTOFF]);
    }

    public function personalCutoff(int $userId): string
    {
        $personal = $this->orm
            ->connection()
            ->fetchOne('SELECT historique_trajets_masque_jusqua FROM utilisateur WHERE id = ?', [$userId]);

        return max((string) $personal, $this->globalCutoff());
    }

    public function cleanForUser(int $userId, DateTimeImmutable $now): void
    {
        $cutoff = $now->format('Y-m-d H:i:s');
        $this->orm->connection()->executeStatement(
            'UPDATE utilisateur SET historique_trajets_masque_jusqua = ?
             WHERE id = ? AND (historique_trajets_masque_jusqua IS NULL OR historique_trajets_masque_jusqua < ?)',
            [$cutoff, $userId, $cutoff],
        );
    }

    public function cleanGlobally(DateTimeImmutable $now): void
    {
        $this->orm->connection()->executeStatement(
            'INSERT INTO parametre (cle, valeur) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE valeur = GREATEST(valeur, VALUES(valeur))',
            [self::GLOBAL_CUTOFF, $now->format('Y-m-d H:i:s')],
        );
    }
}

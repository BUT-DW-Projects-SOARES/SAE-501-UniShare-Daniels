<?php

namespace App\Service\Covoiturage;

use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;

final class RideTransaction
{
    private readonly Connection $database;

    public function __construct(private readonly OrmStore $orm)
    {
        $this->database = $orm->connection();
    }

    /** @param callable(Connection): mixed $operation */
    public function transactional(callable $operation): mixed
    {
        return $this->orm->transactionalWithRetry($operation);
    }

    public function lockUser(int $id): void
    {
        if (
            !$this->database->fetchOne(
                'SELECT id FROM utilisateur WHERE id = ? AND email_verifie_le IS NOT NULL AND approuve_le IS NOT NULL AND suspendu_le IS NULL AND anonymise_le IS NULL FOR UPDATE',
                [$id],
            )
        ) {
            throw new \DomainException('Votre compte doit être actif.');
        }
    }

    public function lockTrip(int $id): array
    {
        $trip = $this->database->fetchAssociative('SELECT * FROM trajet WHERE id = ? FOR UPDATE', [$id]);
        if (!$trip) {
            throw new \DomainException('Ce trajet est introuvable.');
        }

        return $trip;
    }
}

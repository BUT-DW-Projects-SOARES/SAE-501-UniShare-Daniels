<?php

namespace App\Service\Security;

use App\Service\Covoiturage\CompatibilityScorer;
use App\Service\Persistence\OrmStore;

final class CompatibilityPreferences
{
    public function __construct(private readonly OrmStore $orm) {}

    public function update(int $userId, mixed $morning, mixed $evening): void
    {
        $values = [];
        foreach ([$morning, $evening] as $value) {
            if ((!is_int($value) && !is_string($value)) || !preg_match('/^[0-9]{1,3}$/D', (string) $value)) {
                throw new \DomainException(
                    'Choisissez une attente maximale conseillée entière de 15 à 240 minutes pour chaque sens.',
                );
            }
            CompatibilityScorer::validateTolerance((int) $value);
            $values[] = (int) $value;
        }
        if (
            $this->orm->update(
                'utilisateur',
                ['attente_max_aller' => $values[0], 'attente_max_retour' => $values[1]],
                ['id' => $userId],
            ) !== 1
        ) {
            throw new \DomainException('Votre compte est introuvable. Reconnectez-vous.');
        }
    }
}

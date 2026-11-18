<?php

namespace App\Service\Security;

use App\Service\Covoiturage\CompatibilityScorer;

final class CompatibilityPreferences
{
    public function __construct(private readonly AccountProfile $profile) {}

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
        $this->profile->changeCompatibility($userId, $values[0], $values[1]);
    }
}

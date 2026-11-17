<?php

namespace App\Service\Security;

use App\Security\User;
use App\Service\Admin\AdminSettings;
use App\Service\Notification\UniShareMailer;
use Doctrine\DBAL\Connection;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/** Stocke uniquement les empreintes des jetons et réserve leur usage aux comptes actifs. */
final class PasswordReset
{
    public function __construct(
        private readonly Connection $database,
        private readonly UniShareMailer $mailer,
        private readonly PasswordHasherFactoryInterface $hashers,
        private readonly AdminSettings $settings,
    ) {}

    public function requestForEmail(string $email): bool
    {
        return $this->request('email', $email);
    }

    public function requestForUser(int $id): bool
    {
        return $this->request('id', $id);
    }

    private function request(string $field, int|string $value): bool
    {
        $result = $this->database->transactional(function (Connection $db) use ($field, $value): ?array {
            $user = $db->fetchAssociative(
                'SELECT id, email FROM utilisateur WHERE ' .
                    $field .
                    ' = ?
                 AND email_verifie_le IS NOT NULL AND approuve_le IS NOT NULL AND suspendu_le IS NULL FOR UPDATE',
                [$value],
            );
            if (
                !$user ||
                $db->fetchOne(
                    "SELECT id FROM jeton_compte WHERE utilisateur_id = ? AND type = 'reinitialisation'
                 AND expire_le > UTC_TIMESTAMP() + INTERVAL 1 HOUR - INTERVAL 1 MINUTE LIMIT 1",
                    [$user['id']],
                )
            ) {
                return null;
            }

            $token = bin2hex(random_bytes(32));
            $db->executeStatement(
                "INSERT INTO jeton_compte (utilisateur_id, type, jeton_hash, expire_le)
                 VALUES (?, 'reinitialisation', ?, UTC_TIMESTAMP() + INTERVAL 1 HOUR)",
                [$user['id'], hash('sha256', $token)],
            );

            return [$user['email'], $token];
        });
        if ($result === null) {
            return false;
        }

        [$email, $token] = $result;
        $url = $this->mailer->link('unishare_password_reset', ['token' => $token]);

        return $this->mailer->send(
            $email,
            'Réinitialisez votre mot de passe UniShare',
            'Vous avez une heure pour définir votre nouveau mot de passe.',
            $url,
            'Définir mon mot de passe',
        );
    }

    public function reset(string $token, #[\SensitiveParameter] string $password): bool
    {
        if (
            mb_strlen($password) < $this->settings->integer('password_min_length', 12) ||
            strlen($password) > 72 ||
            str_contains($password, "\0")
        ) {
            return false;
        }
        $digest = hash('sha256', $token);

        return $this->database->transactional(function (Connection $db) use ($digest, $password): bool {
            $user = $db->fetchOne(
                "SELECT utilisateur_id FROM jeton_compte WHERE type = 'reinitialisation' AND jeton_hash = ?",
                [$digest],
            );
            if (
                $user === false ||
                $db->fetchOne(
                    'SELECT id FROM utilisateur WHERE id = ? AND email_verifie_le IS NOT NULL AND approuve_le IS NOT NULL AND suspendu_le IS NULL FOR UPDATE',
                    [$user],
                ) === false
            ) {
                return false;
            }
            if (
                !$db->executeStatement(
                    "UPDATE jeton_compte SET utilise_le = UTC_TIMESTAMP() WHERE jeton_hash = ?
                 AND expire_le > UTC_TIMESTAMP() AND utilise_le IS NULL",
                    [$digest],
                )
            ) {
                return false;
            }
            $db->executeStatement(
                "UPDATE jeton_compte SET utilise_le = UTC_TIMESTAMP() WHERE utilisateur_id = ? AND type = 'reinitialisation' AND utilise_le IS NULL",
                [$user],
            );
            $db->update(
                'utilisateur',
                ['mot_de_passe_hash' => $this->hashers->getPasswordHasher(User::class)->hash($password)],
                ['id' => $user],
            );

            return true;
        });
    }
}

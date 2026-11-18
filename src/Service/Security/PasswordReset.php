<?php

namespace App\Service\Security;

use App\Security\User;
use App\Service\Admin\AdminSettings;
use App\Service\Notification\UniShareMailer;
use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/** Stocke uniquement les empreintes des jetons et réserve leur usage aux comptes actifs. */
final class PasswordReset
{
    private readonly Connection $database;

    public function __construct(
        private readonly OrmStore $orm,
        private readonly UniShareMailer $mailer,
        private readonly PasswordHasherFactoryInterface $hashers,
        private readonly AdminSettings $settings,
        private readonly AccountTokenFinalization $finalization,
    ) {
        $this->database = $orm->connection();
    }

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
        $id = $this->database->fetchOne('SELECT id FROM utilisateur WHERE ' . $field . ' = ?', [$value]);
        if ($id === false) {
            return false;
        }
        return (bool) $this->orm->exclusive('reset:' . $id, function () use ($id): bool {
            $pending = $this->orm->transactional(function (Connection $db) use ($id): ?array {
                $user = $db->fetchAssociative(
                    'SELECT email FROM utilisateur WHERE id = ? AND email_verifie_le IS NOT NULL AND approuve_le IS NOT NULL AND suspendu_le IS NULL FOR UPDATE',
                    [$id],
                );
                if (
                    !$user ||
                    User::isDemoAddress(mb_strtolower($user['email'])) ||
                    $this->finalization->blocksPasswordReset($db, (int) $id)
                ) {
                    return null;
                }
                $token = bin2hex(random_bytes(32));
                $expiry = (string) $db->fetchOne('SELECT UTC_TIMESTAMP() + INTERVAL 1 HOUR');
                $entity = $this->orm->insert('jeton_compte', [
                    'utilisateur_id' => $id,
                    'type' => 'reinitialisation',
                    'jeton_hash' => hash('sha256', $token),
                    'expire_le' => $expiry,
                ]);
                $jetonId = $entity->getId();
                $this->finalization->enqueue($db, $jetonId, $expiry);

                return [$user['email'], $token, $jetonId];
            });
            if ($pending === null) {
                return false;
            }
            [$email, $token, $jetonId] = $pending;
            try {
                $url = $this->mailer->link('unishare_password_reset', ['token' => $token]);
            } catch (\Throwable $error) {
                $this->finalization->recordAndFinalize($jetonId, false);
                throw $error;
            }
            $sent = $this->mailer->sendAccountLink(
                $email,
                'Réinitialisez votre mot de passe UniShare',
                'Vous avez une heure pour définir votre nouveau mot de passe.',
                $url,
                'Définir mon mot de passe',
            );
            if ($sent !== null) {
                $this->finalization->recordAndFinalize($jetonId, $sent);
            }

            return $sent === true;
        });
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

        return $this->orm->transactional(function (Connection $db) use ($digest, $password): bool {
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
            if (!$this->finalization->consume($db, $user, 'reinitialisation', $digest)) {
                return false;
            }
            $this->orm->update(
                'utilisateur',
                ['mot_de_passe_hash' => $this->hashers->getPasswordHasher(User::class)->hash($password)],
                ['id' => $user],
            );
            $db->delete('changement_email', ['utilisateur_id' => $user]);
            $db->delete('changement_email_envoi', ['utilisateur_id' => $user]);

            return true;
        });
    }
}

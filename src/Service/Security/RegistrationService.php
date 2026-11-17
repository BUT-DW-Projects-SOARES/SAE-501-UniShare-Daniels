<?php

namespace App\Service\Security;

use App\Security\User;
use App\Service\Admin\AdminSettings;
use App\Service\Notification\UniShareMailer;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/** Un compte doit confirmer son courriel avant de pouvoir être approuvé par un administrateur. */
final class RegistrationService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly PasswordHasherFactoryInterface $passwordHashers,
        private readonly UniShareMailer $mailer,
        private readonly AdminSettings $settings,
    ) {}

    public function register(
        string $email,
        string $firstName,
        string $lastName,
        string $adeIdentifier,
        #[\SensitiveParameter] string $password,
    ): void {
        if (User::isDemoAddress($email)) {
            return;
        }

        $hash = $this->passwordHashers->getPasswordHasher(User::class)->hash($password);

        try {
            $token = $this->connection->transactional(function (Connection $connection) use (
                $email,
                $firstName,
                $lastName,
                $adeIdentifier,
                $hash,
            ): string {
                $connection->executeStatement(
                    'INSERT INTO utilisateur (email, prenom, nom, ade_identifiant, mot_de_passe_hash, role, cree_le)
                     VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
                    [$email, $firstName, $lastName, $adeIdentifier, $hash, 'ROLE_ENSEIGNANT'],
                );

                return $this->createToken((int) $connection->lastInsertId());
            });
        } catch (UniqueConstraintViolationException) {
            // La même réponse ne révèle pas si une adresse possède déjà un compte.
            return;
        }

        $this->sendToken($email, $token);
    }

    public function resend(string $email): void
    {
        $token = $this->connection->transactional(function (Connection $connection) use ($email): ?string {
            $userId = $connection->fetchOne(
                'SELECT id FROM utilisateur
                 WHERE email = ? AND email_verifie_le IS NULL AND suspendu_le IS NULL
                 FOR UPDATE',
                [$email],
            );
            if ($userId === false) {
                return null;
            }

            $days = $this->settings->integer('validation_delai_jours', 14);
            $cooldown = $this->settings->integer('validation_renvoi_cooldown', 60);
            $recent = $connection->fetchOne(
                "SELECT id FROM jeton_compte WHERE utilisateur_id = ? AND type = 'validation_email'
                    AND utilise_le IS NULL AND expire_le > UTC_TIMESTAMP() + INTERVAL " .
                    $days .
                    ' DAY - INTERVAL ' .
                    $cooldown .
                    ' SECOND',
                [$userId],
            );
            if ($recent !== false) {
                return null;
            }

            return $this->createToken((int) $userId);
        });

        if ($token !== null) {
            $this->sendToken($email, $token);
        }
    }

    public function verify(string $token, #[\SensitiveParameter] string $password): bool
    {
        $hash = hash('sha256', $token);
        $userId = $this->connection->fetchOne(
            "SELECT utilisateur_id FROM jeton_compte WHERE jeton_hash = ? AND type = 'validation_email'",
            [$hash],
        );
        if ($userId === false) {
            return false;
        }

        return $this->connection->transactional(function (Connection $connection) use (
            $userId,
            $hash,
            $password,
        ): bool {
            $user = $connection->fetchOne(
                'SELECT id FROM utilisateur
                 WHERE id = ? AND email_verifie_le IS NULL AND suspendu_le IS NULL
                 FOR UPDATE',
                [$userId],
            );
            if ($user === false) {
                return false;
            }
            $consumed = $connection->executeStatement(
                "UPDATE jeton_compte SET utilise_le = UTC_TIMESTAMP()
                 WHERE utilisateur_id = ? AND jeton_hash = ? AND type = 'validation_email'
                   AND utilise_le IS NULL AND expire_le > UTC_TIMESTAMP()",
                [$userId, $hash],
            );
            if ($consumed !== 1) {
                return false;
            }

            $connection->executeStatement(
                "UPDATE jeton_compte SET utilise_le = UTC_TIMESTAMP()
                 WHERE utilisateur_id = ? AND type = 'validation_email' AND utilise_le IS NULL",
                [$userId],
            );
            $connection->executeStatement(
                'UPDATE utilisateur SET email_verifie_le = UTC_TIMESTAMP(), mot_de_passe_hash = ? WHERE id = ?',
                [$this->passwordHashers->getPasswordHasher(User::class)->hash($password), $userId],
            );

            return true;
        });
    }

    private function createToken(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $days = $this->settings->integer('validation_delai_jours', 14);
        $this->connection->executeStatement(
            "INSERT INTO jeton_compte (utilisateur_id, type, jeton_hash, expire_le)
             VALUES (?, 'validation_email', ?, UTC_TIMESTAMP() + INTERVAL " .
                $days .
                ' DAY)',
            [$userId, hash('sha256', $token)],
        );

        return $token;
    }

    private function sendToken(string $email, string $token): void
    {
        $url = $this->mailer->link('unishare_verify_email', ['token' => $token]);
        $this->mailer->send(
            $email,
            'Confirmez votre adresse e-mail UniShare',
            'Confirmez votre adresse. Le lien expire après ' .
                $this->settings->integer('validation_delai_jours', 14) .
                ' jours. Si vous n’avez pas demandé de compte, ignorez ce message.',
            $url,
            'Confirmer mon adresse',
        );
    }
}

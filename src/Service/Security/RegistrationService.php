<?php

namespace App\Service\Security;

use App\Security\User;
use App\Service\Admin\AdminSettings;
use App\Service\Notification\UniShareMailer;
use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/** Un compte doit confirmer son courriel avant de pouvoir être approuvé par un administrateur. */
final class RegistrationService
{
    private readonly Connection $connection;

    public function __construct(
        private readonly OrmStore $orm,
        private readonly PasswordHasherFactoryInterface $passwordHashers,
        private readonly UniShareMailer $mailer,
        private readonly AdminSettings $settings,
        private readonly AccountTokenFinalization $finalization,
    ) {
        $this->connection = $orm->connection();
    }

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
            $token = $this->orm->transactional(function (Connection $connection) use (
                $email,
                $firstName,
                $lastName,
                $adeIdentifier,
                $hash,
            ): string {
                $entity = $this->orm->insert('utilisateur', [
                    'email' => $email,
                    'prenom' => $firstName,
                    'nom' => $lastName,
                    'ade_identifiant' => $adeIdentifier,
                    'mot_de_passe_hash' => $hash,
                    'role' => 'ROLE_ENSEIGNANT',
                    'cree_le' => (string) $connection->fetchOne('SELECT UTC_TIMESTAMP()'),
                ]);

                return $this->createToken((int) $this->orm->row($entity)['id']);
            });
        } catch (UniqueConstraintViolationException) {
            // La même réponse ne révèle pas si une adresse possède déjà un compte.
            return;
        }

        $this->sendToken($email, $this->mailer->link('unishare_verify_email', ['token' => $token]));
    }

    public function resend(string $email): void
    {
        $id = $this->connection->fetchOne('SELECT id FROM utilisateur WHERE email = ?', [$email]);
        if ($id === false) {
            return;
        }
        $this->orm->exclusive('validation:' . $id, function () use ($id): void {
            $pending = $this->orm->transactional(function (Connection $db) use ($id): ?array {
                $user = $db->fetchAssociative(
                    'SELECT email FROM utilisateur WHERE id = ? AND email_verifie_le IS NULL AND suspendu_le IS NULL FOR UPDATE',
                    [$id],
                );
                if (!$user || User::isDemoAddress(mb_strtolower($user['email']))) {
                    return null;
                }
                $tokens = $db->fetchAllAssociative(
                    "SELECT expire_le, utilise_le FROM jeton_compte WHERE utilisateur_id = ? AND type = 'validation_email' ORDER BY id FOR UPDATE",
                    [$id],
                );
                $now = (string) $db->fetchOne('SELECT UTC_TIMESTAMP()');
                $cooldown = $this->settings->integer('validation_renvoi_cooldown', 60);
                $valid = array_filter(
                    $tokens,
                    static fn(array $token): bool => $token['utilise_le'] === null && $token['expire_le'] > $now,
                );
                if (!$valid || $this->finalization->blocksValidationResend($db, (int) $id, $now, $cooldown)) {
                    return null;
                }
                $last = max(array_column($tokens, 'utilise_le'));
                if ($last !== null && strtotime($now . ' UTC') - strtotime($last . ' UTC') < $cooldown) {
                    return null;
                }
                $token = bin2hex(random_bytes(32));
                $expiry = min(array_column($valid, 'expire_le'));
                $entity = $this->orm->insert('jeton_compte', [
                    'utilisateur_id' => $id,
                    'type' => 'validation_email',
                    'jeton_hash' => hash('sha256', $token),
                    'expire_le' => $expiry,
                ]);
                $jetonId = $entity->getId();
                $this->finalization->enqueue($db, $jetonId, $expiry);

                return [$user['email'], $token, $jetonId];
            });
            if ($pending === null) {
                return;
            }
            [$email, $token, $jetonId] = $pending;
            try {
                $url = $this->mailer->link('unishare_verify_email', ['token' => $token]);
            } catch (\Throwable $error) {
                $this->finalization->recordAndFinalize($jetonId, false);
                throw $error;
            }
            $sent = $this->sendToken($email, $url);
            if ($sent !== null) {
                $this->finalization->recordAndFinalize($jetonId, $sent);
            }
        });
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

        return $this->orm->transactional(function (Connection $connection) use ($userId, $hash, $password): bool {
            $user = $connection->fetchOne(
                'SELECT id FROM utilisateur
                 WHERE id = ? AND email_verifie_le IS NULL AND suspendu_le IS NULL
                 FOR UPDATE',
                [$userId],
            );
            if ($user === false || !$this->finalization->consume($connection, $userId, 'validation_email', $hash)) {
                return false;
            }
            $this->orm->update(
                'utilisateur',
                [
                    'email_verifie_le' => gmdate('Y-m-d H:i:s'),
                    'mot_de_passe_hash' => $this->passwordHashers->getPasswordHasher(User::class)->hash($password),
                ],
                ['id' => $userId],
            );

            return true;
        });
    }

    private function createToken(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $days = $this->settings->integer('validation_delai_jours', 14);
        $this->orm->insert('jeton_compte', [
            'utilisateur_id' => $userId,
            'type' => 'validation_email',
            'jeton_hash' => hash('sha256', $token),
            'expire_le' => (new \DateTimeImmutable(
                (string) $this->connection->fetchOne('SELECT UTC_TIMESTAMP()'),
                new \DateTimeZone('UTC'),
            ))
                ->modify('+' . $days . ' days')
                ->format('Y-m-d H:i:s'),
        ]);

        return $token;
    }

    private function sendToken(string $email, string $url): ?bool
    {
        return $this->mailer->sendAccountLink(
            $email,
            'Confirmez votre adresse e-mail UniShare',
            'Confirmez votre adresse avant la fin du délai fixé à votre inscription. Si vous n’avez pas demandé de compte, ignorez ce message.',
            $url,
            'Confirmer mon adresse',
        );
    }
}

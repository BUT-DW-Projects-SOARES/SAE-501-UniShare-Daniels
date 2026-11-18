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

        $this->sendToken($email, $token);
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
                if (!$user) {
                    return null;
                }
                $tokens = $db->fetchAllAssociative(
                    "SELECT expire_le, utilise_le FROM jeton_compte WHERE utilisateur_id = ? AND type = 'validation_email' ORDER BY id FOR UPDATE",
                    [$id],
                );
                $now = (string) $db->fetchOne('SELECT UTC_TIMESTAMP()');
                $valid = array_filter(
                    $tokens,
                    static fn(array $token): bool => $token['utilise_le'] === null && $token['expire_le'] > $now,
                );
                if (!$valid) {
                    return null;
                }
                $last = max(array_column($tokens, 'utilise_le'));
                if (
                    $last !== null &&
                    strtotime($now . ' UTC') - strtotime($last . ' UTC') <
                        $this->settings->integer('validation_renvoi_cooldown', 60)
                ) {
                    return null;
                }
                $token = bin2hex(random_bytes(32));
                $this->orm->insert('jeton_compte', [
                    'utilisateur_id' => $id,
                    'type' => 'validation_email',
                    'jeton_hash' => hash('sha256', $token),
                    'expire_le' => min(array_column($valid, 'expire_le')),
                ]);
                return [$user['email'], $token];
            });
            if ($pending === null) {
                return;
            }
            [$email, $token] = $pending;
            // Le remplacement est utilisable avant l'envoi, sans verrou de ligne pendant SMTP.
            $sent = false;
            try {
                $sent = $this->sendToken($email, $token);
            } finally {
                $this->orm->transactionalWithRetry(function (Connection $db) use ($id, $token, $sent): void {
                    $db->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$id]);
                    if ($sent) {
                        $db->executeStatement(
                            "UPDATE jeton_compte SET utilise_le = UTC_TIMESTAMP() WHERE utilisateur_id = ? AND type = 'validation_email' AND jeton_hash <> ? AND utilise_le IS NULL",
                            [$id, hash('sha256', $token)],
                        );
                        $this->orm->manager()->clear();
                    } else {
                        $this->orm->delete('jeton_compte', [
                            'jeton_hash' => hash('sha256', $token),
                            'utilise_le' => null,
                        ]);
                    }
                });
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

    private function sendToken(string $email, string $token): bool
    {
        $url = $this->mailer->link('unishare_verify_email', ['token' => $token]);
        return $this->mailer->send(
            $email,
            'Confirmez votre adresse e-mail UniShare',
            'Confirmez votre adresse avant la fin du délai fixé à votre inscription. Si vous n’avez pas demandé de compte, ignorez ce message.',
            $url,
            'Confirmer mon adresse',
        );
    }
}

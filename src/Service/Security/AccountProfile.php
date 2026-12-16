<?php

namespace App\Service\Security;

use App\Security\User;
use App\Service\Admin\AdminSettings;
use App\Service\Notification\UniShareMailer;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseException;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/** Les changements sensibles exigent le mot de passe actuel ou la confirmation du nouveau courriel. */
final class AccountProfile
{
    private const ACTIVE_ACCOUNT = 'email_verifie_le IS NOT NULL AND approuve_le IS NOT NULL AND suspendu_le IS NULL AND anonymise_le IS NULL';

    private readonly Connection $database;

    public function __construct(
        private readonly OrmStore $orm,
        private readonly PasswordHasherFactoryInterface $hashers,
        private readonly UniShareMailer $mailer,
        private readonly AdminSettings $settings,
    ) {
        $this->database = $orm->connection();
    }

    /** @return array<string, mixed> Profil sans mot de passe ni lien ADE. */
    public function information(int $id): array
    {
        $row = $this->orm->one('utilisateur', ['id' => $id]);
        if ($row === null) {
            return [];
        }

        return array_intersect_key(
            $row,
            array_flip([
                'email',
                'prenom',
                'nom',
                'ade_identifiant',
                'notifications_site',
                'notifications_email',
                'notifications_push',
                'attente_max_aller',
                'attente_max_retour',
            ]),
        ) + ['has_avatar' => $row['avatar'] !== null];
    }

    public function changeIdentity(int $id, string $first, string $last, ?string $ade = null): void
    {
        foreach ($ade === null ? [$first, $last] : [$first, $last, $ade] as $value) {
            if ($value === '' || mb_strlen($value) > 100 || preg_match('/[\p{Cc}\p{Cf}]/u', $value) !== 0) {
                throw new \DomainException(
                    'Vérifiez le prénom, le nom et, si fourni, l’ID utilisateur ADE. Chaque champ accepte jusqu’à 100 caractères.',
                );
            }
        }
        $changes = ['prenom' => $first, 'nom' => $last];
        if ($ade !== null) {
            $changes['ade_identifiant'] = $ade;
        }
        $this->updateActiveProfile($id, $changes);
    }

    public function minimumPasswordLength(): int
    {
        return $this->settings->integer('password_min_length', 12);
    }

    public function changePassword(
        int $id,
        #[\SensitiveParameter] string $current,
        #[\SensitiveParameter] string $new,
    ): void {
        if (mb_strlen($new) < $this->minimumPasswordLength() || strlen($new) > 72 || str_contains($new, "\0")) {
            throw new \DomainException(
                sprintf(
                    'Choisissez un mot de passe de %d caractères minimum et 72 octets maximum.',
                    $this->minimumPasswordLength(),
                ),
            );
        }
        $hash = $this->requirePassword($id, $current);
        $newHash = $this->hashers->getPasswordHasher(User::class)->hash($new);
        $this->orm->transactional(function (Connection $db) use ($id, $hash, $newHash): void {
            $changed = $db->executeStatement(
                'UPDATE utilisateur SET mot_de_passe_hash = ? WHERE id = ? AND mot_de_passe_hash = ? AND ' .
                    self::ACTIVE_ACCOUNT,
                [$newHash, $id, $hash],
            );
            if ($changed !== 1) {
                throw new \DomainException('Le compte a changé. Réessayez.');
            }
            // Le verrou du hash reste détenu jusqu'à l'invalidation des anciens liens.
            $this->orm->delete('jeton_compte', ['utilisateur_id' => $id, 'type' => 'reinitialisation']);
            $db->delete('changement_email', ['utilisateur_id' => $id]);
            $db->delete('changement_email_envoi', ['utilisateur_id' => $id]);
        });
    }

    public function requestEmail(int $id, #[\SensitiveParameter] string $password, string $email): void
    {
        if (strlen($email) > 180 || !filter_var($email, FILTER_VALIDATE_EMAIL) || User::isDemoAddress($email)) {
            throw new \DomainException('Saisissez une adresse e-mail valide et disponible.');
        }

        $hash = $this->requirePassword($id, $password);
        if ($this->orm->one('utilisateur', ['email' => $email])) {
            throw new \DomainException('Cette adresse est déjà utilisée.');
        }
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        try {
            $url = $this->mailer->link('unishare_account_email', ['token' => $token]);
        } catch (\Throwable $error) {
            throw new \DomainException('L’e-mail n’a pas pu être envoyé. Réessayez.', 0, $error);
        }
        [$address, $pending] = $this->prepareEmailChange($id, $hash, $email, $tokenHash);

        // Le lien provisoire reste utilisable pendant l'envoi hors transaction.
        $this->sendEmailChangeLink($email, $url, $tokenHash);
        $this->finalizeEmailChange($id, $hash, $address, $pending, $email, $tokenHash);
    }

    /** @return array{string, array|false} */
    private function prepareEmailChange(
        int $id,
        #[\SensitiveParameter] string $hash,
        string $email,
        #[\SensitiveParameter] string $tokenHash,
    ): array {
        return $this->orm->transactional(function (Connection $db) use ($id, $hash, $email, $tokenHash): array {
            $user = $db->fetchAssociative(
                'SELECT email, mot_de_passe_hash FROM utilisateur WHERE id = ? AND ' .
                    self::ACTIVE_ACCOUNT .
                    ' FOR UPDATE',
                [$id],
            );
            if (!$user || $user['mot_de_passe_hash'] !== $hash) {
                throw new \DomainException('Le compte a changé. Réessayez.');
            }
            $pending = $db->fetchAssociative('SELECT * FROM changement_email WHERE utilisateur_id = ? FOR UPDATE', [
                $id,
            ]);
            $db->executeStatement(
                'DELETE FROM changement_email_envoi WHERE utilisateur_id = ? AND expire_le <= UTC_TIMESTAMP()',
                [$id],
            );
            $pendingDeliveries = (int) $db->fetchOne(
                'SELECT COUNT(*) FROM changement_email_envoi WHERE utilisateur_id = ?',
                [$id],
            );
            if ($pendingDeliveries >= 5) {
                throw new \DomainException('Trop de liens sont encore en attente. Réessayez plus tard.');
            }
            $db->executeStatement(
                'INSERT INTO changement_email_envoi (jeton_hash, utilisateur_id, nouvelle_adresse, expire_le)
                 VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL 1 HOUR)',
                [$tokenHash, $id, $email],
            );

            return [$user['email'], $pending];
        });
    }

    private function sendEmailChangeLink(
        string $email,
        #[\SensitiveParameter] string $url,
        #[\SensitiveParameter] string $tokenHash,
    ): void {
        try {
            $sent = $this->mailer->sendAccountLink(
                $email,
                'Confirmez votre nouvelle adresse UniShare',
                'Votre ancienne adresse reste active jusqu’à cette confirmation.',
                $url,
                'Confirmer ma nouvelle adresse',
            );
        } catch (\Throwable $error) {
            throw new \DomainException(
                'L’envoi de l’e-mail n’a pas pu être confirmé. Si vous le recevez, vous pouvez essayer son lien.',
                0,
                $error,
            );
        }
        if ($sent === null) {
            throw new \DomainException(
                'L’envoi de l’e-mail n’a pas pu être confirmé. Si vous le recevez, vous pouvez essayer son lien.',
            );
        }
        if ($sent === false) {
            $this->database->delete('changement_email_envoi', ['jeton_hash' => $tokenHash]);
            throw new \DomainException('L’e-mail n’a pas pu être envoyé. Réessayez.');
        }
    }

    private function finalizeEmailChange(
        int $id,
        #[\SensitiveParameter] string $hash,
        string $address,
        #[\SensitiveParameter] array|false $pending,
        string $email,
        #[\SensitiveParameter] string $tokenHash,
    ): void {
        // L'envoi ne remplace qu'une demande encore inchangée, jamais un lien déjà consommé.
        try {
            $saved = $this->orm->transactionalWithRetry(function (Connection $db) use (
                $id,
                $hash,
                $address,
                $pending,
                $email,
                $tokenHash,
            ): bool {
                $user = $db->fetchAssociative(
                    'SELECT email, mot_de_passe_hash FROM utilisateur WHERE id = ? AND ' .
                        self::ACTIVE_ACCOUNT .
                        ' FOR UPDATE',
                    [$id],
                );
                $current = $db->fetchAssociative('SELECT * FROM changement_email WHERE utilisateur_id = ? FOR UPDATE', [
                    $id,
                ]);
                $expiry = $db->fetchOne(
                    'SELECT expire_le FROM changement_email_envoi
                     WHERE jeton_hash = ? AND expire_le > UTC_TIMESTAMP() FOR UPDATE',
                    [$tokenHash],
                );
                if ($expiry === false && $user && $user['email'] === $email) {
                    return true;
                }
                if (
                    !$user ||
                    $user['email'] !== $address ||
                    $user['mot_de_passe_hash'] !== $hash ||
                    $current !== $pending ||
                    $expiry === false
                ) {
                    $db->delete('changement_email_envoi', ['jeton_hash' => $tokenHash]);

                    return false;
                }
                $this->orm->save(
                    'changement_email',
                    ['utilisateur_id' => $id],
                    [
                        'nouvelle_adresse' => $email,
                        'jeton_hash' => $tokenHash,
                        'expire_le' => $expiry,
                    ],
                );
                $db->delete('changement_email_envoi', ['utilisateur_id' => $id]);

                return true;
            });
        } catch (DatabaseException $error) {
            throw new \DomainException(
                'Le courriel a été remis au service d’envoi. Si vous le recevez, essayez son lien de confirmation.',
                0,
                $error,
            );
        }
        if (!$saved) {
            throw new \DomainException('Le compte ou la demande a changé. Réessayez.');
        }
    }

    public function confirmEmail(int $id, string $token): bool
    {
        try {
            return $this->orm->transactional(function (Connection $db) use ($id, $token): bool {
                if (
                    !$db->fetchOne(
                        'SELECT id FROM utilisateur WHERE id = ? AND ' . self::ACTIVE_ACCOUNT . ' FOR UPDATE',
                        [$id],
                    )
                ) {
                    throw new \DomainException(
                        'Ce compte ne peut plus confirmer un changement d’adresse pour le moment.',
                    );
                }
                $hash = hash('sha256', $token);
                $new = $db->fetchOne(
                    'SELECT nouvelle_adresse FROM changement_email WHERE utilisateur_id = ? AND jeton_hash = ?
                    AND expire_le > UTC_TIMESTAMP() FOR UPDATE',
                    [$id, $hash],
                );
                if ($new === false) {
                    $new = $db->fetchOne(
                        'SELECT nouvelle_adresse FROM changement_email_envoi WHERE utilisateur_id = ? AND jeton_hash = ?
                         AND expire_le > UTC_TIMESTAMP() FOR UPDATE',
                        [$id, $hash],
                    );
                }
                if ($new === false) {
                    return false;
                }
                $this->orm->update(
                    'utilisateur',
                    ['email' => $new, 'email_verifie_le' => gmdate('Y-m-d H:i:s')],
                    ['id' => $id],
                );
                $this->orm->delete('changement_email', ['utilisateur_id' => $id]);
                $db->delete('changement_email_envoi', ['utilisateur_id' => $id]);
                $this->orm->delete('jeton_compte', ['utilisateur_id' => $id, 'type' => 'reinitialisation']);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /** @return array{avatar: string|resource, avatar_mime: string}|null */
    public function avatar(int $id): ?array
    {
        $row = $this->orm->one('utilisateur', ['id' => $id]);

        return $row !== null && $row['avatar'] !== null
            ? ['avatar' => $row['avatar'], 'avatar_mime' => $row['avatar_mime']]
            : null;
    }

    public function changeAvatar(int $id, ?UploadedFile $file): void
    {
        if ($file === null) {
            $this->updateActiveProfile($id, ['avatar' => null, 'avatar_mime' => null]);

            return;
        }
        if (!$file->isValid() || $file->getSize() > 1_000_000) {
            throw new \DomainException('Choisissez une image PNG, JPEG ou WebP de 1 Mo maximum.');
        }
        $bytes = file_get_contents($file->getPathname());
        $info = $bytes === false ? false : @getimagesizefromstring($bytes);
        if (
            !$info ||
            $info[0] > 2000 ||
            $info[1] > 2000 ||
            !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)
        ) {
            throw new \DomainException('Choisissez une image PNG, JPEG ou WebP de 2 000 pixels maximum par côté.');
        }
        // Le réencodage retire les métadonnées et tout contenu ajouté au fichier envoyé.
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new \DomainException('Cette image ne peut pas être utilisée.');
        }
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);
        if (!is_string($png) || $png === '') {
            throw new \DomainException('Cette image ne peut pas être enregistrée.');
        }
        $this->updateActiveProfile($id, ['avatar' => $png, 'avatar_mime' => 'image/png']);
    }

    public function changeTheme(int $id, string $theme): void
    {
        $this->updateActiveProfile($id, ['theme_preference' => $theme]);
    }

    public function changeCompatibility(int $id, int $morning, int $evening): void
    {
        $this->updateActiveProfile($id, ['attente_max_aller' => $morning, 'attente_max_retour' => $evening]);
    }

    private function updateActiveProfile(int $id, array $changes): void
    {
        $this->orm->transactional(function (Connection $db) use ($id, $changes): void {
            // Le verrou partagé avec l'administration rend l'anonymisation irréversible.
            if (
                !$db->fetchOne('SELECT id FROM utilisateur WHERE id = ? AND ' . self::ACTIVE_ACCOUNT . ' FOR UPDATE', [
                    $id,
                ])
            ) {
                throw new \DomainException('Le compte a changé. Réessayez.');
            }
            $this->orm->update('utilisateur', $changes, ['id' => $id]);
        });
    }

    private function requirePassword(int $id, #[\SensitiveParameter] string $password): string
    {
        $hash = $this->orm->one('utilisateur', ['id' => $id])['mot_de_passe_hash'] ?? null;
        if (!$hash || !$this->hashers->getPasswordHasher(User::class)->verify($hash, $password)) {
            throw new \DomainException('Le mot de passe actuel est incorrect.');
        }

        return $hash;
    }
}

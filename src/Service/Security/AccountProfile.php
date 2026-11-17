<?php

namespace App\Service\Security;

use App\Security\User;
use App\Service\Admin\AdminSettings;
use App\Service\Notification\UniShareMailer;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;

/** Les changements sensibles exigent le mot de passe actuel ou la confirmation du nouveau courriel. */
final class AccountProfile
{
    public function __construct(
        private readonly Connection $database,
        private readonly PasswordHasherFactoryInterface $hashers,
        private readonly UniShareMailer $mailer,
        private readonly AdminSettings $settings,
    ) {}

    /** @return array<string, mixed> Profil sans mot de passe ni lien ADE. */
    public function information(int $id): array
    {
        return $this->database->fetchAssociative(
            'SELECT email, prenom, nom, ade_identifiant, notifications_email, (avatar IS NOT NULL) AS has_avatar FROM utilisateur WHERE id = ?',
            [$id],
        ) ?:
            [];
    }

    public function changeIdentity(int $id, string $first, string $last, string $ade, bool $notifications): void
    {
        foreach ([$first, $last, $ade] as $value) {
            if ($value === '' || mb_strlen($value) > 100 || preg_match('/[\p{Cc}\p{Cf}]/u', $value) !== 0) {
                throw new \DomainException(
                    'Renseignez le prénom, le nom et un identifiant ADE de 100 caractères maximum.',
                );
            }
        }
        $this->database->update(
            'utilisateur',
            [
                'prenom' => $first,
                'nom' => $last,
                'ade_identifiant' => $ade,
                'notifications_email' => (int) $notifications,
            ],
            ['id' => $id],
        );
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
        $changed = $this->database->executeStatement(
            'UPDATE utilisateur SET mot_de_passe_hash = ? WHERE id = ? AND mot_de_passe_hash = ?',
            [$this->hashers->getPasswordHasher(User::class)->hash($new), $id, $hash],
        );
        if ($changed !== 1) {
            throw new \DomainException('Le compte a changé. Réessayez.');
        }
        $this->database->delete('jeton_compte', ['utilisateur_id' => $id, 'type' => 'reinitialisation']);
    }

    public function requestEmail(int $id, #[\SensitiveParameter] string $password, string $email): void
    {
        if (strlen($email) > 180 || !filter_var($email, FILTER_VALIDATE_EMAIL) || User::isDemoAddress($email)) {
            throw new \DomainException('Saisissez une adresse e-mail valide et disponible.');
        }

        $this->requirePassword($id, $password);
        if ($this->database->fetchOne('SELECT id FROM utilisateur WHERE email = ?', [$email])) {
            throw new \DomainException('Cette adresse est déjà utilisée.');
        }

        $token = bin2hex(random_bytes(32));
        $this->database->executeStatement(
            'INSERT INTO changement_email (utilisateur_id, nouvelle_adresse, jeton_hash, expire_le)
             VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL 1 HOUR)
             ON DUPLICATE KEY UPDATE nouvelle_adresse = VALUES(nouvelle_adresse), jeton_hash = VALUES(jeton_hash), expire_le = VALUES(expire_le)',
            [$id, $email, hash('sha256', $token)],
        );
        if (
            !$this->mailer->send(
                $email,
                'Confirmez votre nouvelle adresse UniShare',
                'Votre ancienne adresse reste active jusqu’à cette confirmation.',
                $this->mailer->link('unishare_account_email', ['token' => $token]),
                'Confirmer ma nouvelle adresse',
            )
        ) {
            throw new \DomainException('L’e-mail n’a pas pu être envoyé. Réessayez.');
        }
    }

    public function confirmEmail(int $id, string $token): bool
    {
        try {
            return $this->database->transactional(static function (Connection $db) use ($id, $token): bool {
                $new = $db->fetchOne(
                    'SELECT nouvelle_adresse FROM changement_email WHERE utilisateur_id = ? AND jeton_hash = ?
                    AND expire_le > UTC_TIMESTAMP() FOR UPDATE',
                    [$id, hash('sha256', $token)],
                );
                if (!$new) {
                    return false;
                }
                $db->executeStatement(
                    'UPDATE utilisateur SET email = ?, email_verifie_le = UTC_TIMESTAMP() WHERE id = ?',
                    [$new, $id],
                );
                $db->delete('changement_email', ['utilisateur_id' => $id]);
                $db->delete('jeton_compte', ['utilisateur_id' => $id, 'type' => 'reinitialisation']);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /** @return array{avatar: string|resource, avatar_mime: string}|null */
    public function avatar(int $id): ?array
    {
        $row = $this->database->fetchAssociative(
            'SELECT avatar, avatar_mime FROM utilisateur WHERE id = ? AND avatar IS NOT NULL',
            [$id],
        );

        return $row ?: null;
    }

    public function changeAvatar(int $id, ?UploadedFile $file): void
    {
        if ($file === null) {
            $this->database->update('utilisateur', ['avatar' => null, 'avatar_mime' => null], ['id' => $id]);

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
        $this->database->update(
            'utilisateur',
            ['avatar' => $png, 'avatar_mime' => 'image/png'],
            ['id' => $id],
            ['avatar' => \Doctrine\DBAL\ParameterType::BINARY],
        );
    }

    private function requirePassword(int $id, #[\SensitiveParameter] string $password): string
    {
        $hash = $this->database->fetchOne('SELECT mot_de_passe_hash FROM utilisateur WHERE id = ?', [$id]);
        if (!$hash || !$this->hashers->getPasswordHasher(User::class)->verify($hash, $password)) {
            throw new \DomainException('Le mot de passe actuel est incorrect.');
        }

        return $hash;
    }
}

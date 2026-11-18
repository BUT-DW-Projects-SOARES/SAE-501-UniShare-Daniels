<?php

namespace App\Service\Admin;

use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Valide les réglages en base et conserve le mot de passe SMTP chiffré et non relisible dans les formulaires. */
final class AdminSettings
{
    public const ADE_ROOM_ALIASES = 'ade_haguenau_room_aliases';

    private const DEFAULTS = [
        'platform_name' => 'UniShare',
        'password_min_length' => '12',
        'default_register_role' => 'ROLE_ENSEIGNANT',
        'validation_delai_jours' => '14',
        'validation_renvoi_cooldown' => '60',
        'theme' => 'clair',
        'mail_couleur' => '#22398E',
        'mail_logo' => '',
        'mail_accueil' => 'Bonjour,',
        'mail_signature' => 'IUT de Haguenau · Université de Strasbourg',
    ];

    public function __construct(
        private readonly OrmStore $orm,
        #[Autowire(env: 'MAILER_DSN')] private readonly string $defaultDsn,
        #[Autowire(env: 'MAILER_FROM')] private readonly string $defaultSender,
        #[Autowire(env: 'ADE_LINK_KEY')] private readonly string $secret,
    ) {}

    public function text(string $name, string $default = ''): string
    {
        $value = $this->orm->one('parametre', ['cle' => $name])['valeur'] ?? false;

        return $value === false ? self::DEFAULTS[$name] ?? $default : (string) $value;
    }

    public function integer(string $name, int $default): int
    {
        return (int) $this->text($name, (string) $default);
    }

    public function sender(): string
    {
        return $this->text('mail_from', $this->defaultSender);
    }

    /** @return array<string, string|bool> */
    public function values(): array
    {
        $parts = parse_url($this->defaultDsn) ?: [];
        $defaults = self::DEFAULTS + [
            'mail_from' => $this->defaultSender,
            'mail_host' => $parts['host'] ?? '',
            'mail_port' => (string) ($parts['port'] ?? (($parts['scheme'] ?? '') === 'smtps' ? 465 : 587)),
            'mail_user' => rawurldecode($parts['user'] ?? ''),
        ];
        $values = [];
        foreach ($defaults as $key => $default) {
            $values[$key] = $this->text($key, $default);
        }
        $values['mail_password'] = '';
        $values['smtp_configured'] = $this->text('mail_password_encrypted') !== '' || isset($parts['pass']);

        return $values;
    }

    /** @param array<string, string> $values */
    public function save(array $values): void
    {
        $validated = [];
        foreach ($values as $name => $value) {
            $value = $name === 'mail_password' ? $value : trim($value);
            if (strlen($value) > 255 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
                throw new AdminOperationException('Une valeur de configuration est trop longue ou invalide.');
            }
            $valid = match ($name) {
                'platform_name' => $value !== '' && mb_strlen($value) <= 80,
                'password_min_length' => ctype_digit($value) && (int) $value >= 8 && (int) $value <= 64,
                'default_register_role' => $value === 'ROLE_ENSEIGNANT',
                'validation_delai_jours' => ctype_digit($value) && (int) $value >= 1 && (int) $value <= 90,
                'validation_renvoi_cooldown' => ctype_digit($value) && (int) $value >= 10 && (int) $value <= 3600,
                'theme' => in_array($value, ['clair', 'sombre'], true),
                'mail_from' => strlen($value) <= 180 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
                'mail_host' => $value === '' ||
                    preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9.-]{0,251}[a-zA-Z0-9])?$/D', $value) === 1,
                'mail_port' => ctype_digit($value) && (int) $value >= 1 && (int) $value <= 65535,
                'mail_user' => strlen($value) <= 180 && !preg_match('/[\r\n]/', $value),
                'mail_password' => strlen($value) <= 128,
                'mail_accueil', 'mail_signature' => !preg_match('/[\r\n]/', $value),
                'mail_couleur' => preg_match('/^#[a-f0-9]{6}$/iD', $value) === 1 && $this->whiteContrast($value) >= 4.5,
                'mail_logo' => $value === '' ||
                    (filter_var($value, FILTER_VALIDATE_URL) !== false &&
                        parse_url($value, PHP_URL_SCHEME) === 'https' &&
                        !parse_url($value, PHP_URL_USER)),
                default => false,
            };
            if (!$valid) {
                throw new AdminOperationException('Le réglage ' . $name . ' est invalide.');
            }
            if ($name === 'mail_password') {
                if ($value !== '') {
                    $validated['mail_password_encrypted'] = $this->encrypt($value);
                }
            } else {
                $validated[$name] = $value;
            }
        }
        $this->orm->transactional(function (Connection $db) use ($validated): void {
            foreach ($validated as $name => $value) {
                $this->orm->save('parametre', ['cle' => $name], ['valeur' => $value]);
            }
        });
    }

    public function mailerDsn(): string
    {
        $host = $this->text('mail_host');
        if ($host === '') {
            return $this->defaultDsn;
        }
        $parts = parse_url($this->defaultDsn) ?: [];
        $smtp = in_array($parts['scheme'] ?? '', ['smtp', 'smtps'], true);
        $defaultScheme = $smtp ? $parts['scheme'] : 'smtp';
        $defaultPort = $parts['port'] ?? ($defaultScheme === 'smtps' ? 465 : 587);
        $port = $this->integer('mail_port', $defaultPort);
        $user = $this->text('mail_user', rawurldecode($parts['user'] ?? ''));
        $encrypted = $this->text('mail_password_encrypted');
        $password = $encrypted !== '' ? $this->decrypt($encrypted) : rawurldecode($parts['pass'] ?? '');

        $credentials =
            $user === '' ? '' : rawurlencode($user) . ($password === '' ? '' : ':' . rawurlencode($password)) . '@';
        // Enregistrer le même serveur ne doit pas supprimer sa politique TLS.
        $scheme = $port === $defaultPort ? $defaultScheme : ($port === 465 ? 'smtps' : 'smtp');
        $options = $smtp && isset($parts['query']) ? '?' . $parts['query'] : '';

        return $scheme . '://' . $credentials . $host . ':' . $port . $options;
    }

    public function projectId(): string
    {
        return $this->text('ade_project_id');
    }

    public function changeProjectId(string $projectId): void
    {
        if ($projectId === '') {
            $this->orm->delete('parametre', ['cle' => 'ade_project_id']);

            return;
        }
        if (preg_match('/^[1-9][0-9]{0,19}$/D', $projectId) !== 1) {
            throw new AdminOperationException('Le projectId ADE doit être un entier positif de 20 chiffres maximum.');
        }

        $this->orm->save('parametre', ['cle' => 'ade_project_id'], ['valeur' => $projectId]);
    }

    public function changeAdeRoomAliases(string $value): void
    {
        $aliases = array_filter(
            array_map('trim', explode("\n", $value)),
            static fn(string $alias): bool => $alias !== '',
        );
        $value = implode("\n", array_unique($aliases));
        if ($value === '') {
            $this->orm->delete('parametre', ['cle' => self::ADE_ROOM_ALIASES]);
            return;
        }
        if (
            mb_strlen($value) > 255 ||
            preg_match('/\A[\p{L}\p{N}][\p{L}\p{N} _().\/-]*(?:\n[\p{L}\p{N}][\p{L}\p{N} _().\/-]*)*\z/u', $value) !== 1
        ) {
            throw new AdminOperationException(
                'Saisissez un code de salle par ligne, avec 255 caractères au total maximum.',
            );
        }
        $this->orm->save('parametre', ['cle' => self::ADE_ROOM_ALIASES], ['valeur' => $value]);
    }

    private function encrypt(string $value): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $encrypted = openssl_encrypt(
            $value,
            'aes-256-gcm',
            hash('sha256', $this->secret, true),
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
        );
        if ($encrypted === false) {
            throw new AdminOperationException('Le secret SMTP n’a pas pu être protégé.');
        }

        return base64_encode($nonce . $tag . $encrypted);
    }

    private function decrypt(string $value): string
    {
        $raw = base64_decode($value, true);
        if ($raw === false || strlen($raw) < 28) {
            throw new AdminOperationException('Le secret SMTP enregistré est invalide.');
        }
        $decrypted = openssl_decrypt(
            substr($raw, 28),
            'aes-256-gcm',
            hash('sha256', $this->secret, true),
            OPENSSL_RAW_DATA,
            substr($raw, 0, 12),
            substr($raw, 12, 16),
        );
        if ($decrypted === false) {
            throw new AdminOperationException('Le secret SMTP ne peut pas être déchiffré.');
        }

        return $decrypted;
    }

    private function whiteContrast(string $color): float
    {
        $luminance = 0;
        foreach ([0.2126, 0.7152, 0.0722] as $index => $weight) {
            $channel = hexdec(substr($color, 1 + $index * 2, 2)) / 255;
            $luminance += ($channel <= 0.04045 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4) * $weight;
        }

        return 1.05 / ($luminance + 0.05);
    }
}

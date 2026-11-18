<?php

namespace App\Service\Admin;

use Doctrine\DBAL\Connection;
use App\Service\Persistence\OrmStore;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Valide les réglages en base et conserve le mot de passe SMTP chiffré et non relisible dans les formulaires. */
final class AdminSettings
{
    public const ADE_ROOM_ALIASES = 'ade_haguenau_room_aliases';

    private const SMTP_SETTINGS = [
        'mail_host',
        'mail_port',
        'mail_user',
        'mail_password_encrypted',
        'mail_password_relay',
    ];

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
        $default = $this->defaultRelay();
        $smtp = $this->smtpSettings();
        $relay = $this->smtpRelay($smtp, $default);
        $defaults = self::DEFAULTS + [
            'mail_from' => $this->defaultSender,
            'mail_host' => $default['host'],
            'mail_port' => (string) $default['port'],
            'mail_user' => $default['user'],
        ];
        $values = [];
        foreach ($defaults as $key => $fallback) {
            $values[$key] = in_array($key, self::SMTP_SETTINGS, true)
                ? $smtp[$key] ?? $fallback
                : $this->text($key, $fallback);
        }
        $values['mail_password'] = '';
        $values['smtp_configured'] =
            ($smtp['mail_host'] ?? '') === ''
                ? $default['password'] !== ''
                : $relay['user'] !== '' && $this->hasSmtpPassword($smtp, $relay, $default);

        return $values;
    }

    /** @param array<string, string> $values */
    public function save(#[\SensitiveParameter] array $values): void
    {
        $validated = [];
        $password = '';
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
                'mail_user' => $value !== '0' && strlen($value) <= 180 && !preg_match('/[\r\n]/', $value),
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
                $password = $value;
            } else {
                $validated[$name] = $value;
            }
        }
        $this->orm->transactionalWithRetry(function (Connection $db) use ($validated, $password, $values): void {
            if (array_intersect_key($values, array_flip(['mail_host', 'mail_port', 'mail_user', 'mail_password']))) {
                $validated += $this->smtpCredentialChanges($validated, $password);
            }
            foreach ($validated as $name => $value) {
                $this->orm->save('parametre', ['cle' => $name], ['valeur' => $value]);
            }
        });
    }

    public function mailerDsn(): string
    {
        return $this->mailOverrideDsn() ?? $this->defaultDsn;
    }

    public function mailerScheme(): string
    {
        $smtp = $this->smtpSettings();
        $default = $this->defaultRelay();

        return ($smtp['mail_host'] ?? '') === '' ? $default['scheme'] : $this->smtpRelay($smtp, $default)['scheme'];
    }

    public function mailOverrideDsn(): ?string
    {
        $smtp = $this->smtpSettings();
        if (($smtp['mail_host'] ?? '') === '') {
            return null;
        }

        $default = $this->defaultRelay();
        $relay = $this->smtpRelay($smtp, $default);
        $options = $default['options'];
        if (strcasecmp($relay['host'], $default['host']) !== 0 || $relay['port'] !== $default['port']) {
            unset($options['peer_fingerprint'], $options['verify_peer']);
        }
        $credentials = '';
        if ($relay['user'] !== '') {
            if (!$this->hasSmtpPassword($smtp, $relay, $default)) {
                throw new AdminOperationException('Renseignez le mot de passe du relais SMTP configuré.');
            }
            $password = $this->hasStoredSmtpPassword($smtp, $relay)
                ? $this->decrypt($smtp['mail_password_encrypted'])
                : $default['password'];
            $credentials = rawurlencode($relay['user']) . ':' . rawurlencode($password) . '@';
            if ($relay['scheme'] === 'smtp') {
                $options['auto_tls'] = 'true';
                $options['require_tls'] = 'true';
            }
        }

        $query = $options === [] ? '' : '?' . http_build_query($options, '', '&', PHP_QUERY_RFC3986);

        return $relay['scheme'] . '://' . $credentials . $relay['host'] . ':' . $relay['port'] . $query;
    }

    private function smtpSettings(bool $lock = false): array
    {
        return $this->orm
            ->connection()
            ->fetchAllKeyValue(
                'SELECT cle, valeur FROM parametre WHERE cle IN (?, ?, ?, ?, ?) ORDER BY cle' .
                    ($lock ? ' FOR UPDATE' : ''),
                self::SMTP_SETTINGS,
            );
    }

    private function defaultRelay(): array
    {
        $parts = parse_url($this->defaultDsn) ?: [];
        $scheme = $parts['scheme'] ?? '';
        $smtp = in_array($scheme, ['smtp', 'smtps'], true);
        parse_str($parts['query'] ?? '', $options);
        $autoTls = ($options['auto_tls'] ?? '') === '' || filter_var($options['auto_tls'], FILTER_VALIDATE_BOOLEAN);
        $implicitTls =
            $scheme === 'smtps' ||
            ($scheme === 'smtp' &&
                $autoTls &&
                defined('OPENSSL_VERSION_NUMBER') &&
                ($parts['host'] ?? '') !== 'localhost');

        return [
            'scheme' => $scheme,
            'host' => $parts['host'] ?? '',
            'port' => $parts['port'] ?? 0 ?: ($smtp ? ($implicitTls ? 465 : 25) : 587),
            'user' => rawurldecode($parts['user'] ?? ''),
            'password' => $smtp ? rawurldecode($parts['pass'] ?? '') : '',
            'options' => $smtp ? $options : [],
        ];
    }

    private function smtpRelay(array $smtp, array $default): array
    {
        $port = isset($smtp['mail_port']) ? (int) $smtp['mail_port'] : $default['port'];
        $scheme = in_array($default['scheme'], ['smtp', 'smtps'], true) ? $default['scheme'] : 'smtp';

        return [
            'scheme' => $port === $default['port'] ? $scheme : ($port === 465 ? 'smtps' : 'smtp'),
            'host' => $smtp['mail_host'] ?? '',
            'port' => $port,
            'user' => $smtp['mail_user'] ?? $default['user'],
        ];
    }

    private function relayIdentity(array $relay): string
    {
        return hash('sha256', serialize([strtolower($relay['host']), $relay['port'], $relay['user']]));
    }

    private function hasStoredSmtpPassword(array $smtp, array $relay): bool
    {
        if (($smtp['mail_password_encrypted'] ?? '') === '') {
            return false;
        }

        $binding = $smtp['mail_password_relay'] ?? $this->legacyRelayIdentity($smtp);

        return $binding === $this->relayIdentity($relay);
    }

    private function legacyRelayIdentity(array $smtp): ?string
    {
        // L'ancien formulaire enregistrait le serveur, le port et l'identifiant ensemble.
        if (!isset($smtp['mail_host'], $smtp['mail_port'], $smtp['mail_user'])) {
            return null;
        }

        return $this->relayIdentity([
            'host' => $smtp['mail_host'],
            'port' => (int) $smtp['mail_port'],
            'user' => $smtp['mail_user'],
        ]);
    }

    private function hasSmtpPassword(array $smtp, array $relay, array $default): bool
    {
        return $this->hasStoredSmtpPassword($smtp, $relay) ||
            ($default['password'] !== '' && $this->relayIdentity($relay) === $this->relayIdentity($default));
    }

    private function smtpCredentialChanges(array $changes, #[\SensitiveParameter] string $password): array
    {
        $smtp = $this->smtpSettings(lock: true);
        $default = $this->defaultRelay();
        $binding = [];
        if (($smtp['mail_password_encrypted'] ?? '') !== '' && !isset($smtp['mail_password_relay'])) {
            $legacy = $this->legacyRelayIdentity($smtp);
            if ($legacy !== null) {
                $binding['mail_password_relay'] = $legacy;
            }
        }
        $next = $this->smtpRelay($changes + $smtp, $default);
        if ($next['host'] === '' || $next['user'] === '') {
            return $binding;
        }
        if ($password !== '') {
            return [
                'mail_password_encrypted' => $this->encrypt($password),
                'mail_password_relay' => $this->relayIdentity($next),
            ];
        }
        if (!$this->hasSmtpPassword($binding + $smtp, $next, $default)) {
            throw new AdminOperationException(
                'Renseignez le mot de passe SMTP pour ce serveur, ce port et cet identifiant.',
            );
        }

        return $binding;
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

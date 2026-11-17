<?php

namespace App\Service\Notification;

/** La liste fermée interdit les destinations privées, les ports et les redirections. */
final class PushValidator
{
    public static function validate(array $input): array
    {
        $endpoint = $input['endpoint'] ?? null;
        $parts = is_string($endpoint) ? parse_url($endpoint) : false;
        if (
            !is_string($endpoint) ||
            strlen($endpoint) > 2048 ||
            !preg_match('~^https://[a-z0-9.-]+/[^\s\\\\#]*$~D', $endpoint) ||
            !$parts ||
            isset($parts['user'], $parts['pass']) ||
            isset($parts['port']) ||
            isset($parts['fragment'])
        ) {
            throw new \DomainException('Abonnement Push invalide.');
        }
        $host = $parts['host'] ?? '';
        if (
            !in_array($host, ['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'], true) &&
            !preg_match('/^[a-z0-9-]+\.notify\.windows\.com$/D', $host)
        ) {
            throw new \DomainException('Abonnement Push invalide.');
        }
        $keys = $input['keys'] ?? null;
        if (!is_array($keys) || ($input['contentEncoding'] ?? 'aes128gcm') !== 'aes128gcm') {
            throw new \DomainException('Abonnement Push invalide.');
        }
        $public = self::decode($keys['p256dh'] ?? null, 65);
        self::decode($keys['auth'] ?? null, 16);
        // Valider le point P-256 avant de stocker la clé fournie par le navigateur.
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $public;
        $key = openssl_pkey_get_public(
            "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n",
        );
        if ($public[0] !== "\x04" || $key === false) {
            throw new \DomainException('Abonnement Push invalide.');
        }
        return [
            'endpoint' => $endpoint,
            'endpoint_hash' => hash('sha256', $endpoint),
            'p256dh' => $keys['p256dh'],
            'auth' => $keys['auth'],
        ];
    }

    private static function decode(mixed $value, int $length): string
    {
        if (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]+$/D', $value)) {
            throw new \DomainException('Abonnement Push invalide.');
        }
        $raw = base64_decode(strtr($value, '-_', '+/'), true);
        if (
            $raw === false ||
            strlen($raw) !== $length ||
            rtrim(strtr(base64_encode($raw), '+/', '-_'), '=') !== $value
        ) {
            throw new \DomainException('Abonnement Push invalide.');
        }
        return $raw;
    }
}

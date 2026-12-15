<?php

namespace App\Service\Notification;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Minishlink\WebPush\VAPID;

/** Les clés restent hors du dépôt et ne sont jamais régénérées implicitement. */
final class PushConfiguration
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        #[Autowire(env: 'default:push_vapid_subject:PUSH_VAPID_SUBJECT')] private readonly string $subject,
        #[Autowire(env: 'APP_PUBLIC_URL')] private readonly string $publicUrl,
    ) {}

    public function credentials(): ?array
    {
        $path = $this->projectDir . '/var/push/vapid.json';
        if (!is_file($path) || !preg_match('/^mailto:[^\s@]+@[^\s@]+$/D', $this->subject)) {
            return null;
        }
        $keys = json_decode(file_get_contents($path), true);
        if (!is_array($keys) || !is_string($keys['publicKey'] ?? null) || !is_string($keys['privateKey'] ?? null)) {
            return null;
        }
        $credentials = ['subject' => $this->subject] + $keys;
        try {
            VAPID::validate($credentials);
            if (!self::validKeyPair($keys)) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }
        return $credentials;
    }

    /** Dériver le point public depuis le scalaire refuse aussi les paires incohérentes. */
    public static function validKeyPair(array $keys): bool
    {
        $raw = [];
        foreach (['publicKey' => 65, 'privateKey' => 32] as $name => $length) {
            $value = $keys[$name] ?? null;
            if (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]+$/D', $value)) {
                return false;
            }
            $decoded = base64_decode(strtr($value, '-_', '+/'), true);
            if (
                $decoded === false ||
                strlen($decoded) !== $length ||
                rtrim(strtr(base64_encode($decoded), '+/', '-_'), '=') !== $value
            ) {
                return false;
            }
            $raw[$name] = $decoded;
        }
        if (
            $raw['publicKey'][0] !== "\x04" ||
            $raw['privateKey'] === str_repeat("\0", 32) ||
            strcmp($raw['privateKey'], hex2bin('ffffffff00000000ffffffffffffffffbce6faada7179e84f3b9cac2fc632551')) >= 0
        ) {
            return false;
        }
        $der = hex2bin('30310201010420') . $raw['privateKey'] . hex2bin('a00a06082a8648ce3d030107');
        $pem =
            "-----BEGIN EC PRIVATE KEY-----\n" .
            chunk_split(base64_encode($der), 64, "\n") .
            "-----END EC PRIVATE KEY-----\n";
        $private = @openssl_pkey_get_private($pem);
        if ($private === false) {
            return false;
        }
        $details = openssl_pkey_get_details($private);
        if (!is_array($details) || !isset($details['ec']['x'], $details['ec']['y'])) {
            return false;
        }
        $derived =
            "\x04" .
            str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT) .
            str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        return hash_equals($derived, $raw['publicKey']);
    }

    public function publicKey(): string
    {
        return $this->credentials()['publicKey'] ?? '';
    }

    public function payload(array $notification = []): string
    {
        $body = (string) ($notification['contenu'] ?? 'Une nouvelle notification est disponible dans votre compte.');
        $preview = NotificationService::preview($notification['type'] ?? '', $body);
        $id = (int) ($notification['notification_id'] ?? 0);
        $path = ($notification['type'] ?? '') === 'trajet_invitation' ? '/trajets#invitations' : '/notifications';
        if ($preview !== $body && $id > 0) {
            $path = '/notifications?message=' . $id;
        }

        return json_encode(
            [
                'id' => $id,
                'title' => match ($notification['type'] ?? '') {
                    'reservation' => 'Réservation de covoiturage',
                    'reservation_annulee' => 'Réservation annulée',
                    'trajet_annule' => 'Covoiturage annulé',
                    'trajet_modifie' => 'Covoiturage modifié',
                    'trajet_message' => 'Message de covoiturage',
                    'trajet_conducteur' => 'Vous êtes conducteur',
                    'trajet_invitation' => 'Invitation à covoiturer',
                    'trajet_invitation_acceptee' => 'Invitation acceptée',
                    'trajet_invitation_refusee' => 'Invitation refusée',
                    default => 'UniShare',
                },
                'body' => mb_substr($preview, 0, 500),
                'url' => rtrim($this->publicUrl, '/') . $path,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        );
    }
}

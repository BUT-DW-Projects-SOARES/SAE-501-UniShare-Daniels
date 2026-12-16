<?php

namespace App\Tests\Functional\Notification;

use App\Security\User;
use Doctrine\DBAL\Connection;
use Minishlink\WebPush\VAPID;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

require_once __DIR__ . '/PushPreferencesTrait.php';
require_once __DIR__ . '/PushSubscriptionsTrait.php';
require_once __DIR__ . '/PushDeliveryTrait.php';
require_once __DIR__ . '/PushEncryptionTrait.php';
require_once __DIR__ . '/PushCancellationTrait.php';

final class PushTest extends WebTestCase
{
    use PushPreferencesTrait;
    use PushSubscriptionsTrait;
    use PushDeliveryTrait;
    use PushEncryptionTrait;
    use PushCancellationTrait;

    private Connection $db;
    private array $ids = [];

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            foreach ($this->ids as $id) {
                $this->db->delete('utilisateur', ['id' => $id]);
            }
        }
        parent::tearDown();
    }

    private function decrypt(string $body, array $receiver, string $authentication): array
    {
        $decode = static fn(string $value): string => base64_decode(strtr($value, '-_', '+/'));
        $public = substr($body, 21, ord($body[20]));
        $pem =
            "-----BEGIN PUBLIC KEY-----\n" .
            chunk_split(
                base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $public),
                64,
                "\n",
            ) .
            "-----END PUBLIC KEY-----\n";
        $privatePem =
            "-----BEGIN EC PRIVATE KEY-----\n" .
            chunk_split(
                base64_encode(
                    hex2bin('30310201010420') . $decode($receiver['privateKey']) . hex2bin('a00a06082a8648ce3d030107'),
                ),
                64,
                "\n",
            ) .
            "-----END EC PRIVATE KEY-----\n";
        $secret = openssl_pkey_derive(openssl_pkey_get_public($pem), openssl_pkey_get_private($privatePem), 32);
        $ikm = hash_hkdf(
            'sha256',
            $secret,
            32,
            "WebPush: info\0" . $decode($receiver['publicKey']) . $public,
            $decode($authentication),
        );
        $salt = substr($body, 0, 16);
        $key = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $encrypted = substr($body, 21 + strlen($public));
        $plain = openssl_decrypt(
            substr($encrypted, 0, -16),
            'aes-128-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            substr($encrypted, -16),
        );
        self::assertIsString($plain);
        return json_decode(substr(rtrim($plain, "\0"), 0, -1), true, 8, JSON_THROW_ON_ERROR);
    }

    private function subscription(): array
    {
        return [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/' . bin2hex(random_bytes(12)),
            'keys' => [
                'p256dh' => VAPID::createVapidKeys()['publicKey'],
                'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='),
            ],
        ];
    }

    private function preference(User $user): mixed
    {
        return $this->db->fetchOne('SELECT notifications_push FROM utilisateur WHERE id = ?', [$user->getId()]);
    }

    private function rowCount(string $table): int
    {
        $params = $this->ids;
        $placeholders = implode(',', array_fill(0, count($params), '?'));
        $sql =
            $table === 'push_outbox'
                ? 'SELECT COUNT(*) FROM push_outbox o JOIN push_subscription s ON s.id = o.subscription_id WHERE s.utilisateur_id IN (' .
                    $placeholders .
                    ')'
                : 'SELECT COUNT(*) FROM ' . $table . ' WHERE utilisateur_id IN (' . $placeholders . ')';
        return (int) $this->db->fetchOne($sql, $params);
    }

    private function account(): User
    {
        $this->db = self::getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $this->db->fetchOne('SELECT DATABASE()'));
        $email = bin2hex(random_bytes(8)) . '@example.invalid';
        $now = gmdate('Y-m-d H:i:s');
        $this->db->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Test',
            'nom' => 'Push',
            'mot_de_passe_hash' => 'unused',
            'role' => 'ROLE_ENSEIGNANT',
            'notifications_email' => 0,
            'email_verifie_le' => $now,
            'approuve_le' => $now,
            'cree_le' => $now,
        ]);
        $this->ids[] = $id = (int) $this->db->lastInsertId();
        return new User($id, $email, 'Test Push', 'ROLE_ENSEIGNANT', 'unused');
    }
}

<?php

namespace App\Service\Notification;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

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
        return ['subject' => $this->subject] + $keys;
    }

    public function publicKey(): string
    {
        return $this->credentials()['publicKey'] ?? '';
    }

    public function payload(): string
    {
        return json_encode(
            [
                'title' => 'UniShare',
                'body' => 'Une nouvelle notification est disponible dans votre compte.',
                'url' => rtrim($this->publicUrl, '/') . '/notifications',
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        );
    }
}

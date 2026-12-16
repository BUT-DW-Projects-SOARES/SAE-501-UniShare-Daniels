<?php

namespace App\Service\Notification;

use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

class PushTransport
{
    public function __construct(
        private readonly PushConfiguration $configuration,
        private readonly array $httpOptions = [],
    ) {}

    public function send(array $subscription): int
    {
        PushValidator::validate(['endpoint' => $subscription['endpoint'], 'keys' => $subscription]);
        $credentials = $this->configuration->credentials();
        if ($credentials === null) {
            throw new \RuntimeException('Push indisponible.');
        }
        $push = new WebPush(
            ['VAPID' => $credentials],
            ['TTL' => 300, 'urgency' => 'normal'],
            5,
            [
                // Une redirection pourrait envoyer la requête vers une adresse qui a échappé à la validation.
                'allow_redirects' => false,
                'connect_timeout' => 3,
            ] + $this->httpOptions,
        );
        $report = $push->sendOneNotification(
            Subscription::create([
                'endpoint' => $subscription['endpoint'],
                'publicKey' => $subscription['p256dh'],
                'authToken' => $subscription['auth'],
                'contentEncoding' => 'aes128gcm',
            ]),
            $this->configuration->payload($subscription),
        );
        return $report->isSuccess() ? 201 : $report->getResponse()?->getStatusCode() ?? 503;
    }
}

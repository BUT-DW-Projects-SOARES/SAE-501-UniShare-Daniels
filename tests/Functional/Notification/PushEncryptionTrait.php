<?php

namespace App\Tests\Functional\Notification;

use App\Service\Notification\NotificationService;
use App\Service\Notification\PushConfiguration;
use App\Service\Notification\PushService;
use App\Service\Notification\PushTransport;
use App\Service\Notification\PushWorker;
use App\Service\Persistence\OrmStore;
use Minishlink\WebPush\VAPID;

trait PushEncryptionTrait
{
    public function testRealTransportSignsAndEncryptsWithoutContactingProvider(): void
    {
        self::createClient();
        $history = [];
        $handler = \GuzzleHttp\HandlerStack::create(
            new \GuzzleHttp\Handler\MockHandler([
                new \GuzzleHttp\Psr7\Response(201),
                new \GuzzleHttp\Psr7\Response(410),
                new \GuzzleHttp\Psr7\Response(503),
            ]),
        );
        $handler->push(\GuzzleHttp\Middleware::history($history));
        $transport = new PushTransport(self::getContainer()->get(PushConfiguration::class), ['handler' => $handler]);
        $receiver = VAPID::createVapidKeys();
        $subscription = $this->subscription();
        $subscription['keys']['p256dh'] = $receiver['publicKey'];
        $input = ['endpoint' => $subscription['endpoint']] +
            $subscription['keys'] + [
                'notification_id' => 51,
                'type' => 'reservation',
                'contenu' => 'Camille Martin a rejoint le trajet aller du 2026-12-03 à 08:15.',
            ];
        foreach ([201, 410, 503] as $status) {
            self::assertSame($status, $transport->send($input));
        }
        self::assertCount(3, $history);
        foreach ($history as $exchange) {
            $request = $exchange['request'];
            self::assertSame('POST', $request->getMethod());
            self::assertSame($input['endpoint'], (string) $request->getUri());
            self::assertStringStartsWith('vapid t=', $request->getHeaderLine('Authorization'));
            self::assertSame('aes128gcm', $request->getHeaderLine('Content-Encoding'));
            self::assertSame('300', $request->getHeaderLine('TTL'));
            self::assertStringNotContainsString('Une nouvelle notification', (string) $request->getBody());
            self::assertGreaterThan(100, strlen((string) $request->getBody()));
            $payload = $this->decrypt((string) $request->getBody(), $receiver, $subscription['keys']['auth']);
            self::assertSame(51, $payload['id']);
            self::assertSame('Réservation de covoiturage', $payload['title']);
            self::assertSame($input['contenu'], $payload['body']);
            self::assertStringEndsWith('/notifications', $payload['url']);
            self::assertSame(['id', 'title', 'body', 'url'], array_keys($payload));
            self::assertFalse($exchange['options']['allow_redirects']);
            self::assertSame(3, $exchange['options']['connect_timeout']);
            self::assertSame(5, $exchange['options']['timeout']);
        }
    }

    public function testEventPayloadsUseOnlyNotificationFieldsAndHaveDistinctTitles(): void
    {
        self::createClient();
        $configuration = self::getContainer()->get(PushConfiguration::class);
        $first = json_decode(
            $configuration->payload([
                'notification_id' => 51,
                'type' => 'reservation',
                'contenu' => 'Camille a rejoint le trajet aller du 2026-12-03 à 08:15.',
                'ade' => 'private-token',
                'gps' => '48.12,7.34',
            ]),
            true,
        );
        $second = json_decode(
            $configuration->payload([
                'notification_id' => 52,
                'type' => 'trajet_annule',
                'contenu' => 'Alex a annulé le trajet retour du 2026-12-03 à 17:15.',
            ]),
            true,
        );
        self::assertNotSame($first['title'], $second['title']);
        self::assertNotSame($first['body'], $second['body']);
        self::assertSame(51, $first['id']);
        self::assertStringNotContainsString('private-token', json_encode($first));
        self::assertStringNotContainsString('48.12', json_encode($first));
    }

    public function testWorkerEncryptsDistinctBusinessNotificationsEndToEnd(): void
    {
        self::createClient();
        $owner = $this->account();
        $receiver = VAPID::createVapidKeys();
        $subscription = $this->subscription();
        $subscription['keys']['p256dh'] = $receiver['publicKey'];
        self::getContainer()->get(PushService::class)->subscribe($owner->getId(), $subscription);
        $notifications = self::getContainer()->get(NotificationService::class);
        $first = 'Camille Martin a rejoint le trajet aller du 2026-12-03 à 08:15.';
        $second = 'Alex Martin a annulé le trajet retour du 2026-12-03 à 17:15.';
        $notifications->publish($owner->getId(), 'reservation', $first);
        $notifications->publish($owner->getId(), 'trajet_annule', $second);
        $history = [];
        $handler = \GuzzleHttp\HandlerStack::create(
            new \GuzzleHttp\Handler\MockHandler([
                new \GuzzleHttp\Psr7\Response(201),
                new \GuzzleHttp\Psr7\Response(201),
            ]),
        );
        $handler->push(\GuzzleHttp\Middleware::history($history));
        $transport = new PushTransport(self::getContainer()->get(PushConfiguration::class), ['handler' => $handler]);
        $worker = new PushWorker(self::getContainer()->get(OrmStore::class), $transport);
        self::assertSame(2, $worker->run());
        self::assertCount(2, $history);
        $one = $this->decrypt((string) $history[0]['request']->getBody(), $receiver, $subscription['keys']['auth']);
        $two = $this->decrypt((string) $history[1]['request']->getBody(), $receiver, $subscription['keys']['auth']);
        self::assertSame($first, $one['body']);
        self::assertSame($second, $two['body']);
        self::assertNotSame($one['id'], $two['id']);
        self::assertNotSame($one['title'], $two['title']);
        self::assertSame(['sent' => 2, 'retried' => 0, 'rejected' => 0, 'expired' => 0], $worker->statistics());
    }
}

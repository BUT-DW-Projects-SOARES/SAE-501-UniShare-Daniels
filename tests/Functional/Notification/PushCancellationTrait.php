<?php

namespace App\Tests\Functional\Notification;

use App\Service\Notification\NotificationService;
use App\Service\Notification\PushConfiguration;
use App\Service\Notification\PushService;
use App\Service\Notification\PushTransport;
use App\Service\Notification\PushWorker;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\DriverManager;
use Minishlink\WebPush\VAPID;

trait PushCancellationTrait
{
    public function testDriverCancellationNamesTheActorAcrossIndependentChannelsAndIsIdempotent(): void
    {
        self::createClient();
        $driver = $this->account();
        $passenger = $this->account();
        $services = self::getContainer();
        $this->db->update('utilisateur', ['prenom' => 'Camille', 'nom' => 'Martin'], ['id' => $driver->getId()]);
        $receiver = VAPID::createVapidKeys();
        $subscription = $this->subscription();
        $subscription['keys']['p256dh'] = $receiver['publicKey'];
        $services->get(PushService::class)->subscribe($passenger->getId(), $subscription);
        $observer = DriverManager::getConnection($this->db->getParams());
        self::assertStringEndsWith('_test', (string) $observer->fetchOne('SELECT DATABASE()'));
        $transport = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $messages = [];
        $trip = 0;
        $transport
            ->expects(self::exactly(4))
            ->method('send')
            ->willReturnCallback(function (\Symfony\Component\Mime\Email $mail) use (
                &$messages,
                &$trip,
                $observer,
                $passenger,
            ): void {
                self::assertFalse($this->db->isTransactionActive());
                self::assertSame('annule', $observer->fetchOne('SELECT statut FROM trajet WHERE id = ?', [$trip]));
                self::assertSame($passenger->getUserIdentifier(), $mail->getTo()[0]->getAddress());
                $messages[] = $mail->getTextBody();
            });
        $mailer = new \App\Service\Notification\UniShareMailer(
            $transport,
            new \Psr\Log\NullLogger(),
            $services->get('router'),
            $services->get('twig'),
            'sender@example.invalid',
            'null://null',
            'https://example.invalid',
            'test',
        );
        $orm = $services->get(OrmStore::class);
        $rides = new \App\Service\Covoiturage\RideService($orm, $services->get(NotificationService::class));
        $mailQueue = new \App\Service\Notification\RideMailQueue($orm, $mailer);
        $date = (new \DateTimeImmutable('tomorrow', new \DateTimeZone('Europe/Paris')))->format('Y-m-d');
        try {
            for ($channels = 0; $channels < 8; ++$channels) {
                $preferences = [
                    'notifications_site' => (bool) ($channels & 1),
                    'notifications_email' => (bool) ($channels & 2),
                    'notifications_push' => (bool) ($channels & 4),
                ];
                $this->db->update('utilisateur', array_map('intval', $preferences), ['id' => $passenger->getId()]);
                $direction = $channels % 2 ? 'aller' : 'retour';
                $this->db->insert('trajet', [
                    'conducteur_id' => $driver->getId(),
                    'date_locale' => $date,
                    'sens' => $direction,
                    'heure_depart' => '17:15:00',
                    'capacite' => 1,
                    'statut' => 'ouvert',
                ]);
                $trip = (int) $this->db->lastInsertId();
                $this->db->insert('reservation', [
                    'trajet_id' => $trip,
                    'passager_id' => $passenger->getId(),
                    'statut' => 'active',
                    'reserve_le' => gmdate('Y-m-d H:i:s'),
                ]);
                $count = $this->rowCount('notification');
                $outbox = $this->rowCount('push_outbox');
                $mailCount = count($messages);
                self::assertTrue($rides->cancel($driver->getId(), $trip));
                $expected = sprintf('Camille Martin a annulé le trajet %s du %s à 17:15.', $direction, $date);
                $notification = $this->db->fetchAssociative(
                    'SELECT * FROM notification WHERE utilisateur_id = ? ORDER BY id DESC LIMIT 1',
                    [$passenger->getId()],
                );
                self::assertSame($expected, $notification['contenu']);
                self::assertSame($driver->getId(), (int) $notification['acteur_id']);
                self::assertSame($preferences['notifications_site'], $notification['masquee_le'] === null);
                self::assertSame(
                    $preferences,
                    $services->get(NotificationService::class)->preferences($passenger->getId()),
                );
                self::assertSame($count + 2, $this->rowCount('notification'));
                self::assertSame($outbox + (int) $preferences['notifications_push'], $this->rowCount('push_outbox'));
                self::assertCount($mailCount, $messages);
                self::assertSame((int) $preferences['notifications_email'], $mailQueue->run()['sent']);
                self::assertCount($mailCount + (int) $preferences['notifications_email'], $messages);
                if ($preferences['notifications_email']) {
                    self::assertStringContainsString($expected, $messages[array_key_last($messages)]);
                }
                self::assertFalse($rides->cancel($driver->getId(), $trip));
                self::assertSame($count + 2, $this->rowCount('notification'));
                self::assertSame($outbox + (int) $preferences['notifications_push'], $this->rowCount('push_outbox'));
                self::assertSame(0, $mailQueue->run()['sent']);
                self::assertCount($mailCount + (int) $preferences['notifications_email'], $messages);
                if ($preferences['notifications_push']) {
                    $history = [];
                    $handler = \GuzzleHttp\HandlerStack::create(
                        new \GuzzleHttp\Handler\MockHandler([new \GuzzleHttp\Psr7\Response(201)]),
                    );
                    $handler->push(\GuzzleHttp\Middleware::history($history));
                    $worker = new PushWorker(
                        $services->get(OrmStore::class),
                        new PushTransport($services->get(PushConfiguration::class), ['handler' => $handler]),
                    );
                    self::assertSame(1, $worker->run());
                    self::assertCount(1, $history);
                    $payload = $this->decrypt(
                        (string) $history[0]['request']->getBody(),
                        $receiver,
                        $subscription['keys']['auth'],
                    );
                    self::assertSame($expected, $payload['body']);
                    self::assertSame((int) $notification['id'], $payload['id']);
                }
            }
        } finally {
            $observer->close();
            $this->db->executeStatement(
                'DELETE r FROM reservation r JOIN trajet t ON t.id = r.trajet_id WHERE t.conducteur_id = ?',
                [$driver->getId()],
            );
            $this->db->delete('trajet', ['conducteur_id' => $driver->getId()]);
        }
    }
}

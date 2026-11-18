<?php

namespace App\Tests\Functional\Notification;

use App\Kernel;
use App\Service\Notification\NotificationService;
use App\Service\Notification\RideMailQueue;
use App\Service\Notification\UniShareMailer;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

final class RideMailQueueTest extends TestCase
{
    private Kernel $kernel;
    private Connection $db;
    private NotificationService $notifications;
    private array $users = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $services = $this->kernel->getContainer()->get('test.service_container');
        $this->db = $services->get(OrmStore::class)->connection();
        self::assertStringEndsWith('_test', (string) $this->db->fetchOne('SELECT DATABASE()'));
        $this->notifications = $services->get(NotificationService::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->users as $id) {
            $this->db->delete('utilisateur', ['id' => $id]);
        }
        $this->kernel->shutdown();
    }

    public function testRollbackDiscardsBothTheNotificationAndItsMail(): void
    {
        $user = $this->account();
        $calls = 0;
        $worker = $this->worker(static function () use (&$calls): void {
            ++$calls;
        });
        $this->db->beginTransaction();
        try {
            $id = $this->notifications->publish($user, 'reservation', 'Message privé', sendEmail: true);
            self::assertIsInt($id);
            self::assertSame(
                'en_attente',
                $this->db->fetchOne('SELECT etat FROM ride_mail_outbox WHERE notification_id = ?', [$id]),
            );
            try {
                $worker->run();
                self::fail('The worker must require committed data.');
            } catch (\LogicException $error) {
                self::assertSame('Le worker doit être exécuté après commit.', $error->getMessage());
            }
            self::assertSame(0, $calls);
        } finally {
            $this->db->rollBack();
        }
        self::assertFalse($this->db->fetchOne('SELECT id FROM notification WHERE id = ?', [$id]));
        self::assertFalse($this->db->fetchOne('SELECT etat FROM ride_mail_outbox WHERE notification_id = ?', [$id]));
    }

    public function testOnlyAnExplicitTemporaryRefusalCanBeRetriedAndAttemptsAreBounded(): void
    {
        $jobs = [];
        $recipients = [];
        foreach (['permanent', 'unknown', 'last', 'abandoned', 'expired', 'disabled'] as $case) {
            $user = $this->account();
            $jobs[$case] = $this->notifications->publish($user, 'trajet_annule', 'Message privé', sendEmail: true);
            self::assertIsInt($jobs[$case]);
            $recipients[$case] = $this->db->fetchOne('SELECT email FROM utilisateur WHERE id = ?', [$user]);
        }
        $this->db->update('ride_mail_outbox', ['tentatives' => 4], ['notification_id' => $jobs['last']]);
        $this->db->update(
            'ride_mail_outbox',
            ['etat' => 'en_cours', 'tentatives' => 1, 'commence_le' => '2020-01-01 00:00:00'],
            ['notification_id' => $jobs['abandoned']],
        );
        $this->db->update(
            'ride_mail_outbox',
            ['cree_le' => '2020-01-01 00:00:00'],
            ['notification_id' => $jobs['expired']],
        );
        $this->db->update('utilisateur', ['notifications_email' => 0], ['email' => $recipients['disabled']]);

        $called = [];
        $worker = $this->worker(static function (Email $message) use (&$called, $recipients): never {
            $case = array_search($message->getTo()[0]->getAddress(), $recipients, true);
            $called[] = $case;
            throw match ($case) {
                'permanent' => new UnexpectedResponseException('SMTP rejected recipient', 550),
                'last' => new UnexpectedResponseException('SMTP unavailable', 451),
                default => new TransportException('Lost SMTP acknowledgement'),
            };
        });
        self::assertSame(
            ['sent' => 0, 'retry' => 0, 'rejected' => 2, 'uncertain' => 2, 'expired' => 1, 'skipped' => 1],
            $worker->run(),
        );
        self::assertSame(['permanent', 'unknown', 'last'], $called);
        foreach (['unknown', 'abandoned'] as $case) {
            self::assertSame(
                'incertain',
                $this->db->fetchOne('SELECT etat FROM ride_mail_outbox WHERE notification_id = ?', [$jobs[$case]]),
            );
        }
        self::assertSame(0, array_sum($worker->run()));
        self::assertCount(3, $called);
    }

    public function testRetrySchedulePreservesTheTimeAndAnonymizedTextOfTheOriginalAction(): void
    {
        $recipient = $this->account();
        $actor = $this->account();
        $now = strtotime('2026-07-01 10:19:00 UTC');
        $id = null;
        $messages = [];
        $worker = $this->worker(static function (Email $message) use (&$messages): never {
            $messages[] = $message->getTextBody();
            throw new UnexpectedResponseException('SMTP temporary refusal', 451);
        });
        try {
            $this->db->executeStatement('SET timestamp = ' . $now);
            $id = $this->notifications->publish(
                $recipient,
                'reservation',
                'Camille Test a rejoint le trajet.',
                $actor,
                sendEmail: true,
                sitePrefix: 'Votre place est réservée. ',
            );
            self::assertIsInt($id);
            $this->db->update('notification', ['cree_le' => '2026-07-01 10:15:00'], ['id' => $id]);

            foreach ([60, 120, 240, 480] as $index => $delay) {
                self::assertSame(1, $worker->run()['retry']);
                $job = $this->db->fetchAssociative(
                    'SELECT etat, tentatives, disponible_le FROM ride_mail_outbox WHERE notification_id = ?',
                    [$id],
                );
                self::assertSame('en_attente', $job['etat']);
                self::assertSame($index + 1, (int) $job['tentatives']);
                self::assertSame(gmdate('Y-m-d H:i:s', $now + $delay), $job['disponible_le']);
                if ($index === 0) {
                    $this->db->update(
                        'notification',
                        ['acteur_id' => null, 'contenu' => 'Un enseignant a rejoint votre covoiturage.'],
                        ['id' => $id],
                    );
                }
                $this->db->executeStatement('SET timestamp = ' . ($now + $delay - 1));
                self::assertSame(0, array_sum($worker->run()));
                $now += $delay;
                $this->db->executeStatement('SET timestamp = ' . $now);
            }
            self::assertSame(1, $worker->run()['rejected']);
            self::assertFalse(
                $this->db->fetchOne('SELECT etat FROM ride_mail_outbox WHERE notification_id = ?', [$id]),
            );
            self::assertCount(5, $messages);
            self::assertStringContainsString('Camille Test a rejoint le trajet.', $messages[0]);
            self::assertStringNotContainsString('Votre place est réservée.', $messages[0]);
            self::assertStringNotContainsString('Action enregistrée le', $messages[0]);
            foreach (array_slice($messages, 1) as $message) {
                self::assertStringContainsString(
                    'Un enseignant a rejoint votre covoiturage. Action enregistrée le 01/07/2026 à 12:15.',
                    $message,
                );
            }
        } finally {
            $this->db->executeStatement('SET timestamp = 0');
        }
    }

    public function testPreferencesPreventReschedulingAnInFlightRefusalAndDemoIsNeverQueued(): void
    {
        $user = $this->account();
        $id = $this->notifications->publish($user, 'reservation', 'Message privé', sendEmail: true);
        $demo = $this->db->fetchOne('SELECT id FROM utilisateur WHERE email = ?', ['daniels.soares@sae501.fr']);
        $demoId = $demo === false ? $this->account('daniels.soares@sae501.fr') : (int) $demo;
        $this->db->beginTransaction();
        try {
            self::assertNull($this->notifications->publish($demoId, 'reservation', 'Exemple', sendEmail: true));
        } finally {
            $this->db->rollBack();
        }

        $calls = 0;
        $worker = $this->worker(function () use ($user, &$calls): never {
            ++$calls;
            $this->notifications->savePreferences($user, true, false, false);
            $this->notifications->savePreferences($user, true, true, false);
            throw new UnexpectedResponseException('SMTP temporary refusal', 451);
        });
        self::assertSame(1, $worker->run()['skipped']);
        self::assertSame(1, $calls);
        self::assertFalse($this->db->fetchOne('SELECT etat FROM ride_mail_outbox WHERE notification_id = ?', [$id]));
    }

    private function account(?string $email = null): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->insert('utilisateur', [
            'email' => $email ?? bin2hex(random_bytes(8)) . '@example.invalid',
            'nom' => 'Test',
            'prenom' => 'Camille',
            'mot_de_passe_hash' => 'unused',
            'role' => 'ROLE_ENSEIGNANT',
            'cree_le' => $now,
            'email_verifie_le' => $now,
            'approuve_le' => $now,
            'notifications_email' => 1,
        ]);
        $id = (int) $this->db->lastInsertId();
        $this->users[] = $id;

        return $id;
    }

    private function worker(callable $send): RideMailQueue
    {
        $services = $this->kernel->getContainer()->get('test.service_container');
        $transport = $this->createMock(MailerInterface::class);
        $transport->method('send')->willReturnCallback($send);
        $mailer = new UniShareMailer(
            $transport,
            new NullLogger(),
            $services->get('router'),
            $services->get('twig'),
            'sender@example.invalid',
            'null://null',
            'https://example.invalid',
            'test',
        );

        return new RideMailQueue($services->get(OrmStore::class), $mailer);
    }
}

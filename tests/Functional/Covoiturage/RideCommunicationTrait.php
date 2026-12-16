<?php

namespace App\Tests\Functional\Covoiturage;

use App\Command\SendRideMailsCommand;
use App\Service\Admin\AdminNotificationService;
use App\Service\Covoiturage\RideService;
use App\Service\Notification\NotificationService;
use App\Service\Notification\PushConfiguration;
use App\Service\Notification\RideMailQueue;
use App\Service\Notification\UniShareMailer;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Email;

trait RideCommunicationTrait
{
    public function testNotificationChannelsControlRealRideMailIndependentlyFromTheSite(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $services = $this->kernel->getContainer()->get('test.service_container');
        $notifications = $services->get(NotificationService::class);
        $transport = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $driverEmail = $this->database->fetchOne('SELECT email FROM utilisateur WHERE id = ?', [$driver]);
        $observer = DriverManager::getConnection($this->database->getParams());
        $trip = 0;
        $attempts = [];
        $bodies = [];
        $transport
            ->expects(self::exactly(3))
            ->method('send')
            ->willReturnCallback(function (Email $mail) use ($observer, &$attempts, &$bodies, &$trip, $driver): void {
                $bodies[] = $mail->getTextBody();
                $attempts[] = [
                    'address' => $mail->getTo()[0]->getAddress(),
                    'is_retry' => str_contains($mail->getTextBody(), 'Action enregistrée le '),
                    'transaction' => $this->database->isTransactionActive(),
                    'reservation' => $observer->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ?', [$trip]),
                    'status' => $observer->fetchOne(
                        'SELECT m.etat FROM ride_mail_outbox m JOIN notification n ON n.id = m.notification_id
                         WHERE n.utilisateur_id = ?',
                        [$driver],
                    ),
                ];
                if (count($attempts) === 1) {
                    throw new UnexpectedResponseException('Temporary SMTP refusal', 451);
                }
            });
        $mailer = new UniShareMailer(
            $transport,
            new \Psr\Log\NullLogger(),
            $this->createStub(\Symfony\Component\Routing\Generator\UrlGeneratorInterface::class),
            $services->get('twig'),
            'sender@example.invalid',
            'null://null',
            'https://example.invalid',
            'test',
        );
        $orm = new OrmStore($this->kernel->getContainer()->get('doctrine'));
        $rides = new RideService($orm, $notifications);
        $services->set(UniShareMailer::class, $mailer);
        $trip = $rides->propose($driver, $this->date, 'aller', '07:15', 2);
        $notifications->savePreferences($driver, false, true, false);
        $this->database->commit();
        try {
            $browser = new KernelBrowser($this->kernel);
            $browser->disableReboot();
            $browser->loginUser($this->securityUser($passenger));
            $page = $browser->request('GET', '/calendrier?date=' . $this->date);
            $browser->submit($page->selectButton('Rejoindre')->first()->form());
            self::assertSame(303, $browser->getResponse()->getStatusCode());
            self::assertSame([], $attempts);
            self::assertSame(0, $notifications->countUnread($driver));
            self::assertSame(1, $notifications->countUnread($passenger));
            $queued = $this->database->fetchAssociative(
                'SELECT m.notification_id, m.etat, m.tentatives, disponible_le > UTC_TIMESTAMP() AS future
                 FROM ride_mail_outbox m JOIN notification n ON n.id = m.notification_id WHERE n.utilisateur_id = ?',
                [$driver],
            );
            self::assertSame('en_attente', $queued['etat']);
            self::assertSame(0, (int) $queued['tentatives']);
            self::assertSame(0, (int) $queued['future']);

            $command = new CommandTester(new SendRideMailsCommand(new RideMailQueue($orm, $mailer)));
            self::assertSame(0, $command->execute([]));
            self::assertCount(1, $attempts);
            self::assertSame(
                1,
                (int) $this->database->fetchOne(
                    "SELECT COUNT(*) FROM ride_mail_outbox WHERE notification_id = ? AND etat = 'en_attente'
                     AND tentatives = 1 AND disponible_le > UTC_TIMESTAMP()",
                    [$queued['notification_id']],
                ),
            );
            self::assertSame(0, $command->execute([]));
            self::assertCount(1, $attempts);
            $this->database->update(
                'ride_mail_outbox',
                ['disponible_le' => '2020-01-01 00:00:00'],
                ['notification_id' => $queued['notification_id']],
            );
            self::assertSame(0, $command->execute([]));
            self::assertStringContainsString('envoyés=1', $command->getDisplay());
            $observed = [
                'address' => $driverEmail,
                'is_retry' => false,
                'transaction' => false,
                'reservation' => 'active',
                'status' => 'en_cours',
            ];
            self::assertSame([$observed, array_replace($observed, ['is_retry' => true])], $attempts);
            self::assertFalse(
                $this->database->fetchOne('SELECT notification_id FROM ride_mail_outbox WHERE notification_id = ?', [
                    $queued['notification_id'],
                ]),
            );

            $notifications->savePreferences($driver, false, false, true);
            self::assertTrue($rides->changeReservation($passenger, $trip, false));
            self::assertSame(0, $notifications->countUnread($driver));
            self::assertSame(2, $notifications->countUnread($passenger));

            $notifications->savePreferences($passenger, true, true, false);
            self::assertTrue($rides->changeReservation($passenger, $trip, true));
            self::assertCount(2, $attempts);
            self::assertSame(0, $command->execute([]));
            self::assertSame(
                $this->database->fetchOne('SELECT email FROM utilisateur WHERE id = ?', [$passenger]),
                $attempts[2]['address'],
            );
            self::assertStringContainsString(
                "Camille Test a rejoint le trajet aller du {$this->date} à 07:15.",
                $bodies[2],
            );
            self::assertStringNotContainsString('Votre place est réservée.', $bodies[2]);
        } finally {
            $observer->close();
            $this->database->delete('reservation', ['trajet_id' => $trip]);
            $this->database->delete('trajet', ['id' => $trip]);
            $this->database->delete('utilisateur', ['id' => $driver]);
            $this->database->delete('utilisateur', ['id' => $passenger]);
        }
    }

    public function testNoteAccessIsIndependentForEachLeg(): void
    {
        $driver = $this->teacher();
        $guest = $this->teacher();
        $other = $this->teacher();
        $note = '<b>Quai 2</b>';
        $pair = $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 2, [$guest], $note);
        $notes = fn(int $viewer, ?\DateTimeImmutable $now = null) => array_column(
            $this->rides->offers($this->date, $viewer, [], $now),
            'note',
            'sens',
        );
        self::assertSame(['aller' => null, 'retour' => null], $notes($other));
        self::assertSame([$note, $note], array_column($this->rides->myRides($guest), 'note'));
        self::assertSame(
            ['aller' => null, 'retour' => $note],
            $notes($guest, new \DateTimeImmutable($this->date . ' 12:00 Europe/Paris')),
        );
        $this->rides->changeReservation($guest, $pair['aller'], false, invitation: true);
        $this->rides->changeReservation($guest, $pair['retour'], true, invitation: true);
        self::assertSame(['aller' => null, 'retour' => $note], $notes($guest));
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($guest));
        foreach (['/trajets', '/calendrier?date=' . $this->date] as $path) {
            $page = $browser->request('GET', $path);
            self::assertCount(1, $page->filter('.ride-note'));
            self::assertStringContainsString('&lt;b&gt;', $page->filter('.ride-note')->html());
        }
        $this->rides->changeReservation($guest, $pair['retour'], false);
        self::assertSame([null], array_column($this->rides->myRides($guest), 'note'));
        self::assertSame(['aller' => null, 'retour' => null], $notes($guest));
    }

    public function testContactRechecksConfirmedRecipientsAndTheirPreferences(): void
    {
        $driver = $this->teacher();
        $first = $this->teacher();
        $second = $this->teacher();
        $guest = $this->teacher();
        $trip = $this->rides->propose($driver, $this->date, 'aller', '07:15', 3, [$guest]);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($driver));
        $page = $browser->request('GET', '/trajets');
        self::assertCount(0, $page->filter('.ride-note, .trip-card-contact'));
        $this->rides->changeReservation($first, $trip, true, 'Privé');
        $this->rides->changeReservation($second, $trip, true);
        self::assertEquals(
            [$driver],
            $this->database->fetchFirstColumn(
                "SELECT utilisateur_id FROM notification WHERE acteur_id = ? AND contenu LIKE '%Privé%'",
                [$first],
            ),
        );
        $this->database->update(
            'utilisateur',
            ['notifications_site' => 0, 'notifications_email' => 1, 'notifications_push' => 1],
            ['id' => $first],
        );
        $endpoint = 'https://push.example.invalid/' . $first;
        $this->database->insert('push_subscription', [
            'utilisateur_id' => $first,
            'endpoint' => $endpoint,
            'endpoint_hash' => hash('sha256', $endpoint),
            'p256dh' => str_repeat('a', 87),
            'auth' => str_repeat('b', 22),
            'cree_le' => gmdate('Y-m-d H:i:s'),
        ]);
        $page = $browser->request('GET', '/trajets');
        $form = $page->selectButton('Envoyer le message')->form(['recipient' => 'all', 'comment' => 'Départ quai 2']);
        $browser->request('POST', $form->getUri(), ['_csrf_token' => 'invalid'] + $form->getPhpValues());
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        $browser->submit($form);
        $browser->submit($form, ['recipient' => (string) $second]);
        $messages = fn() => $this->database->fetchAllNumeric(
            "SELECT n.utilisateur_id, n.masquee_le IS NULL, m.notification_id IS NOT NULL, p.notification_id IS NOT NULL
             FROM notification n LEFT JOIN ride_mail_outbox m ON m.notification_id = n.id
             LEFT JOIN push_outbox p ON p.notification_id = n.id WHERE n.acteur_id = ? AND n.type = 'trajet_message' ORDER BY n.id",
            [$driver],
        );
        self::assertEquals([[$first, 0, 1, 1], [$second, 1, 0, 0], [$second, 1, 0, 0]], $messages());
        $this->rides->changeReservation($second, $trip, false);
        $reject = function (int $actor, string $target, string $text = 'Message') use ($trip): void {
            try {
                $this->rides->contact($actor, $trip, $text, $target);
                self::fail('Envoi non autorisé.');
            } catch (\DomainException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        };
        foreach (['', (string) $guest, (string) $second, '999999', "$first,$second"] as $target) {
            $reject($driver, $target);
        }
        $admin = new AdminNotificationService(new OrmStore($this->kernel->getContainer()->get('doctrine')));
        $rows = $admin->notifications('trajet_message', '', 1)['rows'];
        self::assertNotEmpty($rows);
        foreach ($rows as $row) {
            self::assertStringNotContainsString('Départ quai 2', $row['contenu']);
        }
        $reject($first, (string) $first);
        $reject($second, 'all');
        $reject($guest, 'all');
        $reject($driver, 'all', '  ');
        $reject($driver, 'all', str_repeat('é', 301));
        $this->database->update('trajet', ['date_locale' => '2020-01-01'], ['id' => $trip]);
        $reject($driver, 'all');
        $this->database->update('trajet', ['date_locale' => $this->date, 'statut' => 'annule'], ['id' => $trip]);
        $reject($first, '');
        self::assertCount(3, $messages());
    }

    public function testPrivateMessagesStayOutOfPushPreviews(): void
    {
        $config = $this->kernel->getContainer()->get('test.service_container')->get(PushConfiguration::class);
        foreach (
            ['reservation', 'trajet_invitation_acceptee', 'trajet_invitation', 'trajet_conducteur', 'trajet_message']
            as $type
        ) {
            $body = $type === 'trajet_message' ? 'Message : secret' : 'Trajet. Commentaire : secret';
            $payload = $config->payload(['type' => $type, 'contenu' => $body, 'notification_id' => 42]);
            self::assertStringNotContainsString('secret', $payload);
            self::assertStringEndsWith('/notifications?message=42', json_decode($payload, true)['url']);
        }
    }

    public function testPrivateProposalAndBookingNeverFallBackToTheGroup(): void
    {
        $driver = $this->teacher();
        $first = $this->teacher();
        $guest = $this->teacher();
        $actor = $this->teacher();
        $recipients = fn(string $text) => $this->database->fetchFirstColumn(
            'SELECT utilisateur_id FROM notification WHERE contenu LIKE ? ORDER BY utilisateur_id',
            ['%' . $text . '%'],
        );
        try {
            $this->rides->proposeRoundTrip(
                $driver,
                $this->date,
                '07:15',
                '17:15',
                4,
                [$guest],
                'Choix invalide',
                (string) $first,
            );
            self::fail('Un tiers ne peut pas lire la note.');
        } catch (\DomainException) {
            self::assertSame([], $this->rides->myRides($driver));
        }
        $pair = $this->rides->proposeRoundTrip(
            $driver,
            $this->date,
            '07:15',
            '17:15',
            4,
            [$guest],
            'Invitation privée',
            (string) $guest,
        );
        self::assertSame([null, null], array_column($this->rides->myRides($driver), 'note'));
        self::assertEquals([$guest, $guest], $recipients('Invitation privée'));
        $this->rides->changeReservation($first, $pair['aller'], true);
        try {
            $this->rides->joinProposal($actor, $pair['aller'], 'aller_retour', 'Pas de fuite', (string) $first);
            self::fail('La personne ne participe pas au retour.');
        } catch (\DomainException) {
            self::assertSame([], $recipients('Pas de fuite'));
            self::assertSame([], $this->rides->myRides($actor));
        }
        $this->rides->joinProposal($actor, $pair['aller'], 'aller', 'Seul passager', (string) $first);
        self::assertEquals([$first], $recipients('Seul passager'));
        $this->rides->changeReservation($guest, $pair['aller'], true, 'Accord privé', true, (string) $actor);
        self::assertEquals([$actor], $recipients('Accord privé'));
        self::assertSame(
            1,
            (int) $this->database->fetchOne(
                "SELECT COUNT(*) FROM notification WHERE utilisateur_id = ? AND acteur_id = ? AND type = 'trajet_invitation_acceptee'",
                [$driver, $guest],
            ),
        );
    }

    public function testPrivateDesignationPreservesLongMessageAndTripDetails(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $guest = $this->teacher();
        $this->database->update(
            'utilisateur',
            ['prenom' => str_repeat('A', 100), 'nom' => str_repeat('B', 100)],
            ['id' => $passenger],
        );
        $this->rides->proposeAsPassenger(
            $passenger,
            $driver,
            $this->date,
            'retour',
            '17:15',
            '',
            2,
            [$guest],
            str_repeat('é', 300),
            (string) $driver,
        );
        self::assertSame([null], array_column($this->rides->myRides($guest), 'note'));
        $rows = $this->database->fetchAllKeyValue(
            'SELECT utilisateur_id, contenu FROM notification WHERE acteur_id = ?',
            [$passenger],
        );
        self::assertStringNotContainsString('Commentaire', $rows[$guest]);
        self::assertStringContainsString('retour du ', $rows[$driver]);
        self::assertStringEndsWith(str_repeat('é', 300), $rows[$driver]);
    }

    public function testCommentsAndContactsTargetOnlyConfirmedMembersOfEachLeg(): void
    {
        $driver = $this->teacher();
        $first = $this->teacher();
        $other = $this->teacher();
        $actor = $this->teacher();
        $guest = $this->teacher();
        $this->database->update(
            'utilisateur',
            ['prenom' => str_repeat('A', 100), 'nom' => str_repeat('B', 100)],
            ['id' => $actor],
        );
        $pair = $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 4, [$guest]);
        $this->rides->changeReservation($first, $pair['aller'], true);
        $this->rides->changeReservation($other, $pair['retour'], true);
        $this->rides->joinProposal($actor, $pair['aller'], 'aller', str_repeat('é', 300));
        $recipients = fn(string $text) => $this->database->fetchFirstColumn(
            'SELECT utilisateur_id FROM notification WHERE contenu LIKE ? ORDER BY utilisateur_id',
            ['%' . $text . '%'],
        );
        self::assertEquals(
            [$driver, $first],
            $recipients('aller du ' . $this->date . ' à 07:15. Commentaire : ' . str_repeat('é', 300)),
        );
        $this->rides->contact($actor, $pair['aller'], 'Message collectif');
        self::assertEquals([$driver, $first], $recipients('Message collectif'));
        $this->rides->contact($actor, $pair['aller'], 'Entre passagers', (string) $first);
        self::assertEquals([$first], $recipients('Entre passagers'));
        $this->rides->changeReservation($guest, $pair['retour'], true, 'Retour uniquement', invitation: true);
        self::assertEquals([$driver, $other], $recipients('Retour uniquement'));
        $this->rides->changeReservation($guest, $pair['aller'], false, 'Refus privé', invitation: true);
        self::assertSame([], $recipients('Refus privé'));
    }

    public function testPassengerCanContactTheGroupOfAnActiveReservation(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $trip = $this->rides->propose($driver, $this->date, 'aller', '07:15', 2);
        $this->rides->changeReservation($passenger, $trip, true);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($passenger));
        $page = $browser->request('GET', '/trajets');
        self::assertCount(1, $page->filter('.trip-card-contact'));
        self::assertStringContainsString('Réservation confirmée', $page->filter('.trip-card-status')->text());
        $form = $page->selectButton('Envoyer le message')->form(['comment' => 'On se retrouve à l’entrée ?']);
        $browser->submit($form);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame(
            'Votre message a été envoyé à tous les autres participants confirmés.',
            $browser->followRedirect()->filter('.toast-message')->text(),
        );
        $messages = $this->database->fetchAllAssociative(
            "SELECT utilisateur_id, acteur_id, contenu FROM notification WHERE type = 'trajet_message' AND acteur_id = ?",
            [$passenger],
        );
        self::assertCount(1, $messages);
        self::assertSame($driver, (int) $messages[0]['utilisateur_id']);
        self::assertStringContainsString('On se retrouve à l’entrée ?', $messages[0]['contenu']);

        $this->rides->changeReservation($passenger, $trip, false);
        $browser->submit($form);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        $page = $browser->followRedirect();
        self::assertCount(0, $page->filter('.trip-card-contact'));
        self::assertSame(
            1,
            (int) $this->database->fetchOne(
                "SELECT COUNT(*) FROM notification WHERE type = 'trajet_message' AND acteur_id = ?",
                [$passenger],
            ),
        );
    }
}

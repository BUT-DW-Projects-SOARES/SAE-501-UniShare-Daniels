<?php

namespace App\Tests\Functional\Admin;

use App\Kernel;
use App\Security\User;
use App\Service\Admin\AdminOperationException;
use App\Service\Admin\AdminTripService;
use App\Service\Covoiturage\RideHistory;
use App\Service\Covoiturage\RideService;
use App\Service\Notification\NotificationService;
use App\Service\Notification\RideMailQueue;
use App\Service\Notification\UniShareMailer;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class AdminTripTest extends TestCase
{
    private Kernel $kernel;
    private Connection $db;
    private AdminTripService $admin;
    private RideService $rides;
    private RideHistory $history;
    private RideMailQueue $mailQueue;
    private string $date;
    private array $messages = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        $this->db = $container->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $this->db->fetchOne('SELECT DATABASE()'));
        $this->db->beginTransaction();
        $services = $container->get('test.service_container');
        $transport = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $transport->method('send')->willReturnCallback(function (\Symfony\Component\Mime\Email $mail): void {
            $this->messages[] = [$mail->getTo()[0]->getAddress(), $mail->getTextBody()];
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
        $orm = new OrmStore($container->get('doctrine'));
        $notifications = $services->get(NotificationService::class);
        $this->rides = new RideService($orm, $notifications);
        $this->history = new RideHistory($orm);
        $this->admin = new AdminTripService($orm, $notifications, $this->rides, $this->history);
        $this->mailQueue = new RideMailQueue($orm, $mailer);
        $this->date = (new \DateTimeImmutable('tomorrow', new \DateTimeZone('Europe/Paris')))->format('Y-m-d');
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        $this->kernel->shutdown();
    }

    public function testCleaningHistoryPreservesTripsAndReservationsAndKeepsFutureTripsVisible(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $pair = $this->rides->proposeRoundTrip($driver, $this->date, '08:00', '17:00', 2);
        self::assertSame('17:00:00', $this->admin->crew($pair['aller'])['trip']['associated_time']);
        self::assertSame('08:00:00', $this->admin->crew($pair['retour'])['trip']['associated_time']);
        $this->rides->changeReservation($passenger, $pair['aller'], true);
        $cutoff = new \DateTimeImmutable($this->date . ' 08:00:00', new \DateTimeZone('Europe/Paris'));

        $this->history->cleanForUser($driver, $cutoff);
        $this->history->cleanForUser($driver, $cutoff->modify('-1 hour'));
        self::assertSame($cutoff->format('Y-m-d H:i:s'), $this->history->personalCutoff($driver));
        self::assertSame('', $this->history->personalCutoff($passenger));

        $this->history->cleanGlobally($cutoff);
        $this->history->cleanGlobally($cutoff->modify('-1 hour'));
        self::assertSame($cutoff->format('Y-m-d H:i:s'), $this->history->personalCutoff($passenger));
        $visible = array_map('intval', array_column($this->admin->trips($this->date, '', '', 1)['rows'], 'id'));
        self::assertNotContains($pair['aller'], $visible);
        self::assertContains($pair['retour'], $visible);
        self::assertSame(
            'active',
            $this->db->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ?', [$pair['aller']]),
        );
        self::assertNotNull($this->admin->crew($pair['aller']));
    }

    public function testLinkedTripKeepsItsDateAndDirectionEvenAfterCancellation(): void
    {
        $admin = $this->teacher();
        $this->db->update('utilisateur', ['role' => 'ROLE_ADMIN'], ['id' => $admin]);
        $email = $this->db->fetchOne('SELECT email FROM utilisateur WHERE id = ?', [$admin]);
        $pair = $this->rides->proposeRoundTrip($this->teacher(), $this->date, '08:00', '17:00', 2);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser(new User($admin, $email, 'Camille Test', 'ROLE_ADMIN', 'fixture'));
        $path = '/admin/trajets/' . $pair['aller'];
        $legs = fn() => $this->db->fetchAllAssociative(
            'SELECT date_locale, sens, heure_depart FROM trajet WHERE id IN (?, ?) ORDER BY sens',
            [$pair['aller'], $pair['retour']],
        );
        foreach ([true, false] as $active) {
            $before = $legs();
            if (!$active) {
                $this->admin->cancelTrip($pair['retour']);
            }
            $page = $browser->request('GET', $path);
            self::assertCount(0, $page->filter('#trip-date, #trip-direction'));
            self::assertCount(2, $page->filter('input[type=hidden][name=date], input[type=hidden][name=sens]'));
            self::assertCount((int) $active, $page->filter('[data-associated-time]'));
            $form = $page->selectButton('Enregistrer le trajet')->form();
            foreach (
                [
                    // Isoler le refus du sens en choisissant une heure postérieure au retour.
                    ['sens' => 'retour', 'heure' => '18:00'],
                    ['date' => (new \DateTimeImmutable($this->date))->modify('+1 day')->format('Y-m-d')],
                ]
                as $tampered
            ) {
                $browser->request('POST', $path . '/modifier', $tampered + $form->getPhpValues());
                self::assertStringContainsString(
                    $active
                        ? 'Les trajets liés doivent garder la même date, des sens opposés et un retour après l’aller.'
                        : 'Les trajets liés doivent garder la même date et des sens opposés.',
                    $browser->followRedirect()->text(),
                );
                self::assertSame($before, $legs());
            }
            $hour = $active ? '08:30' : '18:00';
            $form['heure'] = $hour;
            $browser->submit($form);
            self::assertStringContainsString('Le trajet a été modifié.', $browser->followRedirect()->text());
            $before[0]['heure_depart'] = $hour . ':00';
            self::assertSame($before, $legs());
        }
    }

    public function testAdminCanMatchOrCrossTheCancelledDeparture(): void
    {
        foreach (['aller' => 'retour', 'retour' => 'aller'] as $open => $cancelled) {
            $pair = $this->rides->proposeRoundTrip($this->teacher(), $this->date, '08:00', '17:00', 2);
            $this->admin->cancelTrip($pair[$cancelled]);
            foreach ($open === 'aller' ? ['17:00', '18:00'] : ['08:00', '07:00'] as $time) {
                $this->admin->editTrip($pair[$open], $this->date, $open, $time, 2);
                self::assertSame(
                    $time . ':00',
                    $this->db->fetchOne('SELECT heure_depart FROM trajet WHERE id = ?', [$pair[$open]]),
                );
            }
        }
    }

    public function testBulkDeletionRequiresAdminTokenAndConfirmation(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $admin = $this->teacher();
        $this->db->update('utilisateur', ['role' => 'ROLE_ADMIN'], ['id' => $admin]);
        $pair = $this->rides->proposeRoundTrip($driver, $this->date, '08:00', '17:00', 2);
        $this->rides->changeReservation($passenger, $pair['aller'], true);
        $this->admin->cancelTrip($pair['retour']);

        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $path = '/admin/trajets/tout-supprimer';
        foreach ([$driver => 'ROLE_ENSEIGNANT', $admin => 'ROLE_ADMIN'] as $id => $role) {
            $email = $this->db->fetchOne('SELECT email FROM utilisateur WHERE id = ?', [$id]);
            $browser->loginUser(new User($id, $email, 'Camille Test', $role, 'fixture'));
            $browser->request('POST', $path, ['confirmation' => 'SUPPRIMER', '_csrf_token' => 'invalide']);
            self::assertSame(403, $browser->getResponse()->getStatusCode());
        }

        $page = $browser->request('GET', '/admin/trajets?date=2000-01-01');
        self::assertStringContainsString('Aucun trajet trouvé.', $page->text());
        self::assertCount(0, $page->selectButton('Nettoyer l’historique'));

        $trigger = $page->selectButton('Supprimer tous les trajets');
        self::assertSame('dialog', $trigger->attr('aria-haspopup'));
        $dialog = $page->filter('dialog#' . $trigger->attr('aria-controls'));
        self::assertSame('SUPPRIMER', $dialog->filter('input[name="confirmation"]')->attr('pattern'));
        $form = $dialog->selectButton('Supprimer')->form();
        $browser->submit($form, ['confirmation' => 'NON']);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame(
            2,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM trajet WHERE conducteur_id = ?', [$driver]),
        );

        $page = $browser->followRedirect();
        $form = $page->filter('#admin_trips_delete_all-dialog')->selectButton('Supprimer')->form();
        $browser->submit($form, ['confirmation' => 'SUPPRIMER']);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM trajet'));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM reservation'));
        self::assertSame(
            3,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM utilisateur WHERE id IN (?, ?, ?)', [
                $driver,
                $passenger,
                $admin,
            ]),
        );
        self::assertSame(0, $this->admin->deleteAllTrips());
        $page = $browser->followRedirect();
        self::assertCount(0, $page->filter('#admin_trips_delete_all-dialog')->selectButton('Supprimer'));
        self::assertCount(0, $page->selectButton('Nettoyer l’historique'));
    }

    public function testInvalidPairEditsAreAtomicAndSilent(): void
    {
        $driver = $this->teacher();
        $pair = $this->rides->proposeRoundTrip($driver, $this->date, '08:00', '17:00', 2);
        $before = $this->db->fetchAllAssociative('SELECT * FROM trajet WHERE conducteur_id = ? ORDER BY id', [$driver]);
        foreach (
            [
                ['retour', $this->date, 'retour', '07:00'],
                ['retour', (new \DateTimeImmutable($this->date))->modify('+1 day')->format('Y-m-d'), 'retour', '17:00'],
                ['retour', $this->date, 'aller', '17:00'],
                ['retour', $this->date, 'retour', '08:00'],
                ['aller', $this->date, 'aller', '17:00'],
                ['aller', $this->date, 'aller', '18:00'],
            ]
            as [$member, $date, $direction, $time]
        ) {
            try {
                $this->admin->editTrip($pair[$member], $date, $direction, $time, 2);
                self::fail('An inconsistent linked pair must be rejected.');
            } catch (AdminOperationException $error) {
                self::assertStringContainsString('trajets liés', $error->getMessage());
            }
            self::assertSame(
                $before,
                $this->db->fetchAllAssociative('SELECT * FROM trajet WHERE conducteur_id = ? ORDER BY id', [$driver]),
            );
            self::assertSame(
                0,
                (int) $this->db->fetchOne('SELECT COUNT(*) FROM notification WHERE utilisateur_id = ?', [$driver]),
            );
            self::assertSame([], $this->messages);
        }
    }

    public function testValidPairEditionPreservesIndependentReservationsAndOrphanWorks(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $pair = $this->rides->proposeRoundTrip($driver, $this->date, '08:00', '17:00', 2);
        $this->rides->changeReservation($passenger, $pair['aller'], true);
        $this->admin->editTrip($pair['retour'], $this->date, 'retour', '18:00', 3);
        self::assertSame(
            '08:00:00',
            $this->db->fetchOne('SELECT heure_depart FROM trajet WHERE id = ?', [$pair['aller']]),
        );
        self::assertSame(
            'active',
            $this->db->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ?', [$pair['aller']]),
        );
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM reservation WHERE trajet_id = ?', [$pair['retour']]),
        );
        $this->admin->cancelTrip($pair['retour']);
        self::assertSame('ouvert', $this->db->fetchOne('SELECT statut FROM trajet WHERE id = ?', [$pair['aller']]));
        self::assertNull($this->admin->crew($pair['aller'])['trip']['associated_time']);
        $this->admin->deleteTrip($pair['retour']);
        $this->admin->editTrip($pair['aller'], $this->date, 'aller', '09:00', 1);
        self::assertSame(
            '09:00:00',
            $this->db->fetchOne('SELECT heure_depart FROM trajet WHERE id = ?', [$pair['aller']]),
        );
        self::assertSame(
            1,
            (int) $this->db->fetchOne('SELECT COUNT(*) FROM trajet WHERE conducteur_id = ?', [$driver]),
        );
        try {
            $this->admin->editTrip($pair['aller'], $this->date, 'aller', '09:30', 0);
            self::fail('Capacity must remain valid.');
        } catch (AdminOperationException) {
            self::assertSame(
                1,
                (int) $this->db->fetchOne('SELECT capacite FROM trajet WHERE id = ?', [$pair['aller']]),
            );
        }
    }

    public function testAdminMessagesIncludeOldAndNewDetailsAndRespectMailPreference(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $trip = $this->rides->propose($driver, $this->date, 'aller', '08:00', 2);
        $this->rides->changeReservation($passenger, $trip, true);
        $this->db->update('utilisateur', ['notifications_email' => 1], ['id' => $driver]);
        $newDate = (new \DateTimeImmutable($this->date))->modify('+1 day')->format('Y-m-d');
        foreach ([$driver, $passenger] as $participant) {
            $this->db->insert('creneau_cours', [
                'calendrier_id' => $this->db->fetchOne('SELECT id FROM calendrier_ade WHERE utilisateur_id = ?', [
                    $participant,
                ]),
                'uid_ical' => 'new-date',
                'identifiant_occurrence' => 'once',
                'date_locale' => $newDate,
                'debut_utc' => $newDate . ' 07:00:00',
                'fin_utc' => $newDate . ' 16:00:00',
            ]);
        }
        $this->db->commit();
        try {
            $this->admin->editTrip($trip, $newDate, 'retour', '09:00', 3);
            $message = $this->db->fetchOne(
                "SELECT contenu FROM notification WHERE utilisateur_id = ? AND type = 'trajet_modifie'",
                [$driver],
            );
            foreach (
                [
                    'trajet aller du ' . (new \DateTimeImmutable($this->date))->format('d/m/Y') . ' à 08:00 (2 places)',
                    'trajet retour du ' . (new \DateTimeImmutable($newDate))->format('d/m/Y') . ' à 09:00 (3 places)',
                ]
                as $detail
            ) {
                self::assertStringContainsString($detail, $message);
            }
            self::assertSame([], $this->messages);
            self::assertSame(1, $this->mailQueue->run()['sent']);
            self::assertCount(1, $this->messages);
            self::assertStringContainsString($message, $this->messages[0][1]);
            self::assertSame(
                $this->db->fetchOne('SELECT email FROM utilisateur WHERE id = ?', [$driver]),
                $this->messages[0][0],
            );
            $this->admin->cancelTrip($trip);
            $cancellation = $this->db->fetchOne(
                "SELECT contenu FROM notification WHERE utilisateur_id = ? AND type = 'trajet_annule'",
                [$driver],
            );
            foreach (['retour', (new \DateTimeImmutable($newDate))->format('d/m/Y'), '09:00'] as $detail) {
                self::assertStringContainsString($detail, $cancellation);
            }
            self::assertCount(1, $this->messages);
            self::assertSame(1, $this->mailQueue->run()['sent']);
            self::assertCount(2, $this->messages);
            self::assertStringContainsString($cancellation, $this->messages[1][1]);
            self::assertSame(
                $message,
                $this->db->fetchOne(
                    "SELECT contenu FROM notification WHERE utilisateur_id = ? AND type = 'trajet_modifie'",
                    [$passenger],
                ),
            );
        } finally {
            $this->db->delete('reservation', ['trajet_id' => $trip]);
            $this->db->delete('trajet', ['id' => $trip]);
            $this->db->delete('utilisateur', ['id' => $driver]);
            $this->db->delete('utilisateur', ['id' => $passenger]);
        }
    }

    public function testCancellationCanResumeAfterAConcurrentPassengerLock(): void
    {
        $passenger = $this->teacher();
        $driver = $this->teacher();
        $trip = $this->rides->propose($driver, $this->date, 'aller', '08:00', 2);
        self::assertTrue($this->rides->changeReservation($passenger, $trip, true));
        $this->db->commit();

        $locker = DriverManager::getConnection($this->db->getParams());
        $timeout = (int) $this->db->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        try {
            self::assertStringEndsWith('_test', (string) $locker->fetchOne('SELECT DATABASE()'));
            $locker->beginTransaction();
            $locker->fetchOne('SELECT id FROM utilisateur WHERE id = ? FOR UPDATE', [$passenger]);
            $this->db->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

            try {
                $this->admin->cancelTrip($trip);
                self::fail('L’annulation doit attendre le verrou du passager.');
            } catch (AdminOperationException $error) {
                self::assertStringContainsString('momentanément occupé', $error->getMessage());
            }
            self::assertSame('ouvert', $this->db->fetchOne('SELECT statut FROM trajet WHERE id = ?', [$trip]));
            self::assertSame(
                'active',
                $this->db->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ?', [$trip]),
            );

            $locker->rollBack();
            self::assertTrue($this->rides->changeReservation($passenger, $trip, false));
            self::assertTrue($this->admin->cancelTrip($trip));
            self::assertFalse($this->admin->cancelTrip($trip));
            self::assertSame('annule', $this->db->fetchOne('SELECT statut FROM trajet WHERE id = ?', [$trip]));
        } finally {
            $locker->close();
            $this->db->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . $timeout);
            $this->db->delete('reservation', ['trajet_id' => $trip]);
            $this->db->delete('trajet', ['id' => $trip]);
            $this->db->delete('utilisateur', ['id' => $driver]);
            $this->db->delete('utilisateur', ['id' => $passenger]);
        }
    }

    private function teacher(): int
    {
        $this->db->insert('utilisateur', [
            'email' => bin2hex(random_bytes(8)) . '@example.invalid',
            'prenom' => 'Camille',
            'nom' => 'Test',
            'mot_de_passe_hash' => 'fixture',
            'role' => 'ROLE_ENSEIGNANT',
            'cree_le' => '2026-11-17 12:00:00',
            'email_verifie_le' => '2026-11-17 12:00:00',
            'approuve_le' => '2026-11-17 12:00:00',
            'notifications_email' => 0,
        ]);
        $id = (int) $this->db->lastInsertId();
        $this->db->insert('calendrier_ade', [
            'utilisateur_id' => $id,
            'url_ical_chiffree' => 'fixture',
            'statut_sync' => 'reussi',
        ]);
        $this->db->insert('creneau_cours', [
            'calendrier_id' => (int) $this->db->lastInsertId(),
            'uid_ical' => 'fixture',
            'identifiant_occurrence' => 'once',
            'date_locale' => $this->date,
            'debut_utc' => $this->date . ' 07:00:00',
            'fin_utc' => $this->date . ' 16:00:00',
        ]);
        return $id;
    }
}

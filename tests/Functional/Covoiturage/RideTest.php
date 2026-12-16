<?php

namespace App\Tests\Functional\Covoiturage;

use App\Command\SendRideMailsCommand;
use App\Kernel;
use App\Security\User;
use App\Service\Ade\CalendarImport;
use App\Service\Admin\AdminNotificationService;
use App\Service\Covoiturage\RideCalendar;
use App\Service\Covoiturage\RideService;
use App\Service\Covoiturage\RideTransaction;
use App\Service\Notification\NotificationService;
use App\Service\Notification\PushConfiguration;
use App\Service\Notification\RideMailQueue;
use App\Service\Notification\UniShareMailer;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Email;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RideTest extends TestCase
{
    private Kernel $kernel;
    private Connection $database;
    private RideService $rides;
    private RideTransaction $transactions;
    private string $date;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $this->database = $this->kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $this->database->fetchOne('SELECT DATABASE()'));
        $this->database->beginTransaction();
        $orm = new \App\Service\Persistence\OrmStore($this->kernel->getContainer()->get('doctrine'));
        $this->transactions = new RideTransaction($orm);
        $this->rides = new RideService(
            $orm,
            $this->kernel->getContainer()->get('test.service_container')->get(NotificationService::class),
        );
        $this->date = (new \DateTimeImmutable('tomorrow', new \DateTimeZone('Europe/Paris')))->format('Y-m-d');
    }

    protected function tearDown(): void
    {
        if ($this->database->isTransactionActive()) {
            $this->database->rollBack();
        }
        $this->kernel->shutdown();
    }

    public function testPresenceNormalizesClockRollbackAndKeepsOrdinaryAndSummerCivilTimes(): void
    {
        $teacher = $this->teacher();
        $calendar = $this->database->fetchOne('SELECT id FROM calendrier_ade WHERE utilisateur_id = ?', [$teacher]);
        foreach (
            [
                ['2026-10-25', '00:45:00', '01:15:00', [['02:00', '02:15'], ['02:45', '03:00']], 120, 180],
                ['2026-10-25', '00:15:00', '01:45:00', [['02:00', '03:00']], 120, 180],
                ['2026-10-25', '00:45:00', '01:00:00', [['02:45', '03:00']], 165, 180],
                ['2026-03-29', '00:30:00', '01:30:00', [['01:30', '03:30']], 90, 210],
                ['2026-11-19', '07:00:00', '09:00:00', [['08:00', '10:00']], 480, 600],
                ['2026-11-19', '07:00:10', '07:00:50', [['08:00', '08:00']], 480, 480],
            ]
            as [$date, $from, $until, $expected, $first, $last]
        ) {
            $this->database->delete('creneau_cours', ['calendrier_id' => $calendar]);
            $this->database->insert('creneau_cours', [
                'calendrier_id' => $calendar,
                'uid_ical' => 'clock',
                'identifiant_occurrence' => 'once',
                'date_locale' => $date,
                'debut_utc' => $date . ' ' . $from,
                'fin_utc' => $date . ' ' . $until,
            ]);
            $presence = $this->rides->presence($date, $teacher)[$teacher];
            self::assertSame(
                $expected,
                array_map(static fn(array $block): array => [$block['start'], $block['end']], $presence['blocks']),
            );
            self::assertSame($first, $presence['first']);
            self::assertSame($last, $presence['last']);
            foreach ($presence['blocks'] as $block) {
                self::assertGreaterThanOrEqual(0, $block['start_minute']);
                self::assertGreaterThanOrEqual($block['start_minute'], $block['end_minute']);
                self::assertLessThanOrEqual(1440, $block['end_minute']);
            }
            self::assertSame(
                $date . ' ' . $until,
                $this->database->fetchOne('SELECT fin_utc FROM creneau_cours WHERE calendrier_id = ?', [$calendar]),
            );
        }
    }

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

    public function testJoinedPresenceRowsReplaceRecommendationsWithoutChangingTheTimeline(): void
    {
        $twig = $this->kernel->getContainer()->get('test.service_container')->get('twig');
        foreach (
            [
                [['aller'], ['retour'], false],
                [['retour'], ['aller'], false],
                [['aller', 'retour'], [], false],
                [[], ['aller'], true],
                [[], ['retour'], true],
                [[], ['aller', 'retour'], true],
                [[], [], false],
            ]
            as [$joined, $recommended, $showRecommendation]
        ) {
            $html = $twig->render('calendar/_presence.html.twig', [
                'teacher' => [
                    'id' => 1,
                    'name' => 'Camille Test',
                    'has_avatar' => false,
                    'first_label' => '08 h 00',
                    'last_label' => '17 h 00',
                    'track_left' => 0,
                    'track_width' => 100,
                    'delays' => [],
                    'blocks' => [],
                    'comparison' => [
                        'morning_score' => 100,
                        'evening_score' => 65,
                        'morning_gap' => 0,
                        'evening_gap' => 30,
                    ],
                    'joined_directions' => $joined,
                    'recommended_directions' => $recommended,
                ],
                'own' => false,
                'day' => [
                    'date' => '2099-01-01',
                    'axisFirst' => '8 h',
                    'axisMiddle' => '12 h 30',
                    'axisLast' => '17 h',
                ],
                'today' => '2099-01-02',
            ]);
            self::assertStringNotContainsString('presence-highlight-', $html);
            self::assertSame($showRecommendation, str_contains($html, 'recommended-presence'));
            self::assertSame($showRecommendation, str_contains($html, 'presence-recommendation'));
            self::assertSame($joined !== [], str_contains($html, 'presence-crew'));
            self::assertStringNotContainsString('presence-status-placeholder', $html);
            self::assertStringContainsString('presence-comparison', $html);
            self::assertStringContainsString('presence-track', $html);
            $expectedScore = match ($showRecommendation ? $recommended : []) {
                ['aller'] => 100,
                ['retour'] => 65,
                default => 83,
            };
            self::assertStringContainsString($expectedScore . ' % compatible', $html);
        }
    }

    public function testOutermostLockFailuresAreRetriedAtMostThreeTimes(): void
    {
        $this->database->rollBack();
        $attempts = 0;

        $result = $this->transactions->transactional(static function () use (&$attempts): string {
            if (++$attempts < 3) {
                throw new class extends \RuntimeException implements \Doctrine\DBAL\Exception\RetryableException {};
            }
            return 'committed';
        });
        self::assertSame('committed', $result);
        self::assertSame(3, $attempts);
        self::assertFalse($this->database->isTransactionActive());
        $attempts = 0;
        try {
            $this->transactions->transactional(static function () use (&$attempts): void {
                ++$attempts;
                throw new class extends \RuntimeException implements \Doctrine\DBAL\Exception\RetryableException {};
            });
            self::fail('The third lock failure must propagate.');
        } catch (\Doctrine\DBAL\Exception\RetryableException) {
            self::assertSame(3, $attempts);
        }
    }

    public function testNestedLockFailureIsNeverRetried(): void
    {
        $attempts = 0;
        try {
            $this->transactions->transactional(static function () use (&$attempts): void {
                ++$attempts;
                throw new class extends \RuntimeException implements \Doctrine\DBAL\Exception\RetryableException {};
            });
            self::fail('A nested lock failure must propagate.');
        } catch (\Doctrine\DBAL\Exception\RetryableException) {
            self::assertSame(1, $attempts);
            self::assertTrue($this->database->isTransactionActive());
        }
    }

    public function testLastPlaceCannotBeOverbookedAndCancellationFreesIt(): void
    {
        $driver = $this->teacher();
        $first = $this->teacher();
        $second = $this->teacher();
        $trip = $this->rides->propose($driver, $this->date, 'aller', '07:15', 1);

        self::assertTrue($this->rides->changeReservation($first, $trip, true));
        self::assertFalse($this->rides->changeReservation($first, $trip, true));
        try {
            $this->rides->changeReservation($second, $trip, true);
            self::fail('La dernière place a été réservée deux fois.');
        } catch (\DomainException $exception) {
            self::assertSame('Toutes les places sont réservées.', $exception->getMessage());
        }
        self::assertSame(
            1,
            (int) $this->database->fetchOne(
                "SELECT COUNT(*) FROM reservation WHERE trajet_id = ? AND statut = 'active'",
                [$trip],
            ),
        );
        self::assertTrue($this->rides->changeReservation($first, $trip, false));
        self::assertTrue($this->rides->changeReservation($second, $trip, true));
        self::assertSame(0, (int) $this->rides->offers($this->date, $second)[0]['available']);
    }

    public function testDriverCannotJoinOwnCarAndCreatingANewRideWithoutAdeIsAllowed(): void
    {
        $driver = $this->teacher();
        $absent = $this->teacher(false);
        $trip = $this->rides->propose($driver, $this->date, 'aller', '07:15', 2);
        try {
            $this->rides->changeReservation($driver, $trip, true);
            self::fail('Cette réservation devait être refusée.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Vous conduisez ce trajet', $exception->getMessage());
        }
        self::assertSame(
            0,
            (int) $this->database->fetchOne('SELECT COUNT(*) FROM reservation WHERE trajet_id = ?', [$trip]),
        );
        self::assertGreaterThan(0, $this->rides->propose($absent, $this->date, 'retour', '17:15', 2));
    }

    public function testSuspendedDriverCannotReceiveANewReservation(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $trip = $this->rides->propose($driver, $this->date, 'aller', '07:15', 1);
        $this->database->update('utilisateur', ['suspendu_le' => gmdate('Y-m-d H:i:s')], ['id' => $driver]);

        $this->expectException(\DomainException::class);
        $this->rides->changeReservation($passenger, $trip, true);
    }

    public function testPlanningChangesPreservePublishedRideAndKeepItBookable(): void
    {
        $driver = $this->teacher();
        $booked = $this->teacher();
        $newPassenger = $this->teacher(false);
        $trip = $this->rides->propose($driver, $this->date, 'aller', '07:15', 2);
        self::assertTrue($this->rides->changeReservation($booked, $trip, true));
        $rideBefore = $this->database->fetchAssociative('SELECT * FROM trajet WHERE id = ?', [$trip]);
        $bookingBefore = $this->database->fetchAssociative('SELECT * FROM reservation WHERE trajet_id = ?', [$trip]);
        $orm = $this->kernel->getContainer()->get('test.service_container')->get(OrmStore::class);
        $http = new MockHttpClient(
            new MockResponse("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Fixture//FR\r\nEND:VCALENDAR\r\n"),
        );
        $import = new CalendarImport($orm, 'fixture-key', $http);

        self::assertSame(0, $import->sync($driver, 'https://adecons.unistra.fr/export?projectId=7'));
        $import->remove($booked);

        self::assertSame($rideBefore, $this->database->fetchAssociative('SELECT * FROM trajet WHERE id = ?', [$trip]));
        self::assertSame(
            $bookingBefore,
            $this->database->fetchAssociative('SELECT * FROM reservation WHERE trajet_id = ?', [$trip]),
        );
        $offer = $this->rides->offers($this->date, $newPassenger)[0];
        self::assertSame($trip, (int) $offer['id']);
        self::assertTrue($offer['can_join']);
        self::assertFalse($offer['recommended']);

        $browser = new KernelBrowser($this->kernel);
        $browser->loginUser($this->securityUser($newPassenger));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertCount(1, $page->selectButton('Rejoindre'));
        self::assertCount(0, $page->filter('.ride-edit'));

        self::assertTrue($this->rides->changeReservation($newPassenger, $trip, true));
        self::assertSame('active', $this->rides->myRides($booked)[0]['reservation_status']);
        self::assertTrue($this->rides->changeReservation($booked, $trip, false));
        self::assertSame('ouvert', $this->rides->myRides($driver)[0]['statut']);
    }

    public function testDriverCanEditTheirRideWithoutAdeAndKeepsPassengerNotified(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $trip = $this->rides->propose($driver, $this->date, 'aller', '07:15', 2);
        $this->rides->changeReservation($passenger, $trip, true);
        $this->database->delete('calendrier_ade', ['utilisateur_id' => $driver]);
        $destination = (new \DateTimeImmutable($this->date))->modify('+1 day')->format('Y-m-d');

        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($driver));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertCount(1, $page->filter('.ride-edit'));
        self::assertSame('ride-edit-' . $trip, $page->selectButton('Modifier le trajet')->attr('aria-controls'));
        self::assertCount(1, $page->filter('dialog#ride-edit-' . $trip));
        $page = $browser->request('GET', '/trajets');
        self::assertCount(1, $page->selectButton('Modifier le trajet'));
        self::assertCount(1, $page->filter('dialog#ride-edit-' . $trip));
        $form = $page->selectButton('Enregistrer le trajet')->form([
            'date' => $destination,
            'direction' => 'retour',
            'departure' => '17:30',
            'capacity' => '3',
        ]);
        $browser->submit($form);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame(
            ['date_locale' => $destination, 'sens' => 'retour', 'heure_depart' => '17:30:00', 'capacite' => 3],
            $this->database->fetchAssociative(
                'SELECT date_locale, sens, heure_depart, capacite FROM trajet WHERE id = ?',
                [$trip],
            ),
        );
        self::assertSame('active', $this->rides->myRides($passenger)[0]['reservation_status']);
        self::assertStringContainsString(
            '17:30',
            (string) $this->database->fetchOne(
                "SELECT contenu FROM notification WHERE utilisateur_id = ? AND type = 'trajet_modifie' AND acteur_id = ?",
                [$passenger, $driver],
            ),
        );

        $browser->request('POST', '/trajets/' . $trip . '/modifier', ['_csrf_token' => 'incorrect']);
        self::assertSame(403, $browser->getResponse()->getStatusCode());

        $this->expectExceptionMessage('Seul le conducteur peut modifier ce trajet.');
        $this->rides->edit($trip, $destination, 'retour', '18:00', 3, $passenger);
    }

    public function testStatisticsCountFinishedRidesAndOnlyExposePersonalCompanions(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $stranger = $this->teacher();
        $other = $this->teacher();
        $this->database->update('utilisateur', ['nom' => 'CompagnonVisible'], ['id' => $driver]);
        $this->database->update('utilisateur', ['nom' => 'CompagnonPrive'], ['id' => $stranger]);

        $mine = $this->rides->propose($driver, $this->date, 'aller', '07:15', 2);
        $external = $this->rides->propose($stranger, $this->date, 'retour', '18:00', 2);
        $solo = $this->rides->propose($stranger, $this->date, 'aller', '08:00', 1);
        $this->rides->changeReservation($passenger, $mine, true, 'Rendez-vous à l’entrée.');
        $this->rides->changeReservation($other, $external, true);
        self::assertStringContainsString(
            'Rendez-vous à l’entrée.',
            (string) $this->database->fetchOne(
                "SELECT contenu FROM notification WHERE utilisateur_id = ? AND type = 'reservation'",
                [$driver],
            ),
        );

        $this->database->update('trajet', ['date_locale' => '2020-05-12'], ['id' => $mine]);
        $this->database->update('trajet', ['date_locale' => '2020-04-01'], ['id' => $external]);
        $this->database->update('trajet', ['date_locale' => '2020-05-12'], ['id' => $solo]);

        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->request('GET', '/statistiques?mois=2020-05');
        self::assertSame(302, $browser->getResponse()->getStatusCode());
        $browser->loginUser($this->securityUser($passenger));
        $page = $browser->request('GET', '/statistiques?mois=2020-05');
        self::assertSame(200, $browser->getResponse()->getStatusCode());
        self::assertSame('Moi', $page->filter('.statistics-tabs a[aria-current]')->text());
        self::assertCount(12, $page->filter('.statistics-bars li'));
        self::assertSame('1', $page->filter('.statistics-bars .is-selected .statistics-bar-value')->text());
        self::assertCount(1, $page->filter('.statistics-history li'));
        self::assertStringContainsString('CompagnonVisible', $page->text());
        self::assertStringNotContainsString('CompagnonPrive', $page->text());
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        $global = $browser->request('GET', '/statistiques?mois=2020-05&vue=globale');
        self::assertSame('Globale', $global->filter('.statistics-tabs a[aria-current]')->text());
        self::assertSame(
            ['1', '2'],
            $global->filter('.statistics-metric')->first()->filter('dd')->each(static fn($cell) => $cell->text()),
        );
        self::assertCount(0, $global->filter('.statistics-history'));
        self::assertStringNotContainsString('CompagnonVisible', $global->text());
    }

    public function testOneTripPerDirectionAndIndependentReturn(): void
    {
        $firstDriver = $this->teacher();
        $otherDriver = $this->teacher();
        $passenger = $this->teacher();
        $morning = $this->rides->propose($firstDriver, $this->date, 'aller', '07:15', 2);
        $otherMorning = $this->rides->propose($otherDriver, $this->date, 'aller', '08:15', 2);
        $evening = $this->rides->propose($otherDriver, $this->date, 'retour', '18:15', 2);

        self::assertTrue($this->rides->changeReservation($passenger, $morning, true));
        self::assertTrue($this->rides->changeReservation($passenger, $evening, true));
        $this->expectException(\DomainException::class);
        $this->rides->changeReservation($passenger, $otherMorning, true);
    }

    public function testOnlyDriverCanCancelAndRecipientsAreNotDuplicated(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $trip = $this->rides->propose($driver, $this->date, 'aller', '07:15', 2);
        $this->rides->changeReservation($passenger, $trip, true);
        try {
            $this->rides->cancel($passenger, $trip);
            self::fail('Un passager ne peut pas annuler le trajet.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('conducteur', $exception->getMessage());
        }

        self::assertTrue($this->rides->cancel($driver, $trip));
        self::assertFalse($this->rides->cancel($driver, $trip));
        self::assertSame('annule', $this->database->fetchOne('SELECT statut FROM trajet WHERE id = ?', [$trip]));
        self::assertSame(
            'annulee',
            $this->database->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ?', [$trip]),
        );
        self::assertSame(
            2,
            (int) $this->database->fetchOne(
                "SELECT COUNT(*) FROM notification WHERE type = 'trajet_annule' AND utilisateur_id IN (?, ?)",
                [$driver, $passenger],
            ),
        );
    }

    public function testPresenceKeepsEachCourseBlockAndComputesDirectionScores(): void
    {
        $teacher = $this->teacher();
        $peer = $this->teacher();
        $people = $this->rides->presence($this->date, $teacher);
        self::assertArrayHasKey($teacher, $people);
        self::assertArrayHasKey($peer, $people);
        self::assertCount(2, $people[$teacher]['blocks']);
        self::assertSame('08:00', $people[$teacher]['blocks'][0]['start']);
        self::assertSame('12:00', $people[$teacher]['blocks'][0]['end']);
        self::assertSame('14:00', $people[$teacher]['blocks'][1]['start']);
        self::assertSame(100, $people[$peer]['comparison']['morning_score']);
        self::assertSame(0, $people[$peer]['comparison']['evening_gap']);
    }

    public function testOffersRankByDirectionAndStopRecommendingAnAlreadyBookedDirection(): void
    {
        $viewer = $this->teacher();
        $best = $this->teacher();
        $other = $this->teacher();
        $this->database->executeStatement(
            "UPDATE creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id
             SET c.debut_utc = DATE_ADD(c.debut_utc, INTERVAL 1 HOUR)
             WHERE a.utilisateur_id = ? AND c.uid_ical = ?",
            [$other, 'fixture-' . $other . '-0'],
        );
        $lessCompatible = $this->rides->propose($other, $this->date, 'aller', '07:00', 2);
        $mostCompatible = $this->rides->propose($best, $this->date, 'aller', '07:15', 2);
        $return = $this->rides->propose($other, $this->date, 'retour', '17:00', 2);
        $offers = $this->rides->offers($this->date, $viewer);
        self::assertSame([$mostCompatible, $return, $lessCompatible], array_map('intval', array_column($offers, 'id')));
        self::assertSame([100, 100, 85], array_column($offers, 'score'));
        self::assertSame([true, true, false], array_column($offers, 'recommended'));
        $this->rides->changeReservation($viewer, $mostCompatible, true);
        $offers = $this->rides->offers($this->date, $viewer);
        self::assertFalse($offers[0]['recommended']);
        self::assertFalse($offers[2]['recommended']);
        $this->rides->propose($best, $this->date, 'retour', '16:30', 2);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($viewer));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertSame(1, $page->filter('.ride.in-crew')->count());
        self::assertStringContainsString('Votre covoiturage · Aller', $page->filter('.ride.in-crew')->text());
        self::assertStringContainsString('Votre conducteur · Aller', $page->filter('.presence-crew')->text());
        self::assertStringContainsString('Trajet recommandé · Retour', $page->filter('.recommended-ride')->text());
        self::assertCount(0, $page->filter('.presence-row.in-crew .presence-recommendation'));
        self::assertCount(0, $page->filter('.presence-row.in-crew.recommended-presence'));
    }

    public function testDriverSeesThePassengerIdentityAndTheFreedPlace(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $this->database->update('utilisateur', ['prenom' => 'Alex', 'nom' => 'Martin'], ['id' => $passenger]);
        $trip = $this->rides->propose($driver, $this->date, 'aller', '07:15', 2);
        $this->rides->changeReservation($passenger, $trip, true);
        self::assertSame('Alex Martin', $this->rides->myRides($driver)[0]['passengers'][0]['name']);
        self::assertStringContainsString(
            'Alex Martin a rejoint',
            $this->database->fetchOne(
                "SELECT contenu FROM notification WHERE utilisateur_id = ? AND type = 'reservation' ORDER BY id DESC LIMIT 1",
                [$driver],
            ),
        );
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($driver));
        $page = $browser->request('GET', '/trajets');
        self::assertStringContainsString('Alex Martin', $page->filter('.ride-passengers')->text());
        $this->rides->changeReservation($passenger, $trip, false);
        self::assertSame([], $this->rides->myRides($driver)[0]['passengers']);
        self::assertStringContainsString(
            'Alex Martin a quitté',
            $this->database->fetchOne(
                "SELECT contenu FROM notification WHERE utilisateur_id = ? AND type = 'reservation_annulee' ORDER BY id DESC LIMIT 1",
                [$driver],
            ),
        );
    }

    public function testHttpFormsPublishAndReserveWithCsrf(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($driver));

        $browser->request('POST', '/trajets/proposer', ['_csrf_token' => 'invalid']);
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertSame(200, $browser->getResponse()->getStatusCode());
        $browser->submit(
            $page->selectButton('Enregistrer le covoiturage')->form([
                'role' => 'driver',
                'direction' => 'aller',
                'departure' => '07:15',
                'capacity' => '2',
            ]),
        );
        self::assertSame(303, $browser->getResponse()->getStatusCode());

        $browser->loginUser($this->securityUser($passenger));
        $calendar = '/calendrier?date=' . $this->date . '&vue=personnalise&du=' . $this->date . '&au=' . $this->date;
        $page = $browser->request('GET', $calendar);
        $browser->submit($page->selectButton('Rejoindre')->first()->form());
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame($calendar, $browser->getResponse()->headers->get('Location'));
        $page = $browser->followRedirect();
        self::assertSame('Votre place est réservée.', $page->filter('.toast-message')->text());

        $browser->submit($page->selectButton('Quitter le trajet')->form());
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame($calendar, $browser->getResponse()->headers->get('Location'));
        $page = $browser->followRedirect();
        self::assertSame('Votre réservation a été annulée.', $page->filter('.toast-message')->text());

        $browser->submit($page->selectButton('Rejoindre')->form());
        $browser->followRedirect();
        $page = $browser->request('GET', '/trajets');
        self::assertStringContainsString('Réservation confirmée', $page->filter('.trip-card-status')->text());
        self::assertCount(1, $page->filter('.trip-card-actions > details:last-child.trip-card-contact'));
        $browser->submit($page->selectButton('Confirmer mon départ')->form());
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame('/trajets', $browser->getResponse()->headers->get('Location'));
    }

    public function testRoundTripSharesDurableGroupAndActionsRemainIndependent(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $ids = $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 1);
        $rows = $this->database->fetchAllAssociative(
            'SELECT * FROM trajet WHERE conducteur_id = ? ORDER BY heure_depart',
            [$driver],
        );
        self::assertCount(2, $rows);
        self::assertSame($ids['aller'], (int) $rows[0]['id']);
        self::assertSame($ids['retour'], (int) $rows[1]['id']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/D', $rows[0]['groupe_aller_retour']);
        self::assertSame($rows[0]['groupe_aller_retour'], $rows[1]['groupe_aller_retour']);
        self::assertSame([1, 1], array_map('intval', array_column($rows, 'capacite')));
        $this->rides->changeReservation($passenger, $ids['retour'], true);
        $offers = array_column($this->rides->offers($this->date, $passenger), null, 'sens');
        self::assertSame(1, (int) $offers['aller']['available']);
        self::assertSame(0, (int) $offers['retour']['available']);
        self::assertFalse((bool) $offers['aller']['booked']);
        self::assertSame('17:15:00', $offers['aller']['associated_time']);
        $this->rides->cancel($driver, $ids['aller']);
        self::assertSame(
            'ouvert',
            $this->database->fetchOne('SELECT statut FROM trajet WHERE id = ?', [$ids['retour']]),
        );
        self::assertSame(
            'active',
            $this->database->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ?', [$ids['retour']]),
        );
        $mine = array_column($this->rides->myRides($driver), null, 'sens');
        self::assertSame($ids['aller'], (int) $mine['retour']['associated_id']);
        self::assertSame($rows[0]['groupe_aller_retour'], $mine['aller']['groupe_aller_retour']);
        $this->rides->changeReservation($passenger, $ids['retour'], false);
        self::assertSame(
            'annule',
            $this->database->fetchOne('SELECT statut FROM trajet WHERE id = ?', [$ids['aller']]),
        );
        self::assertSame(1, (int) $this->rides->offers($this->date, $passenger)[0]['available']);
    }

    public function testSecondInsertFailureRollsBackTheFirstRide(): void
    {
        $driver = $this->teacher();
        $manager = $this->kernel->getContainer()->get('doctrine')->getManager();
        $listener = new class {
            private int $flushes = 0;
            public function onFlush(): void
            {
                if (++$this->flushes === 2) {
                    throw new \RuntimeException('Second insertion failed');
                }
            }
        };
        $manager->getEventManager()->addEventListener(['onFlush'], $listener);
        try {
            $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 2);
            self::fail('La seconde insertion doit échouer.');
        } catch (\RuntimeException $error) {
            self::assertSame('Second insertion failed', $error->getMessage());
        } finally {
            $manager->getEventManager()->removeEventListener(['onFlush'], $listener);
        }
        self::assertSame(
            0,
            (int) $this->database->fetchOne('SELECT COUNT(*) FROM trajet WHERE conducteur_id = ?', [$driver]),
        );
    }

    public function testPassengerPublishesForAnotherMemberWithoutAdeAndNotifiesDriver(): void
    {
        $passenger = $this->teacher(false);
        $driver = $this->teacher(false);
        $this->database->update(
            'utilisateur',
            ['notifications_email' => 1, 'notifications_push' => 1, 'notifications_site' => 1],
            ['id' => $driver],
        );
        $endpoint = 'https://push.example.invalid/' . $driver;
        $this->database->insert('push_subscription', [
            'utilisateur_id' => $driver,
            'endpoint' => $endpoint,
            'endpoint_hash' => hash('sha256', $endpoint),
            'p256dh' => str_repeat('a', 87),
            'auth' => str_repeat('b', 22),
            'cree_le' => gmdate('Y-m-d H:i:s'),
        ]);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($passenger));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertCount(0, $page->filter('input[name="driver_id"][value="' . $passenger . '"]'));
        $button = $page->selectButton('Enregistrer le covoiturage');
        $form = $button->form(['role' => 'passenger', 'capacity' => 1, 'direction' => 'aller_retour']);
        $browser->request('POST', $form->getUri(), array_merge($form->getPhpValues(), ['driver_id' => $driver]));
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertCount(2, $this->rides->myRides($passenger));
        self::assertSame([0, 0], array_map('intval', array_column($this->rides->myRides($driver), 'available')));
        $messages = $this->database->fetchFirstColumn(
            "SELECT n.contenu FROM notification n JOIN ride_mail_outbox m ON m.notification_id = n.id
             JOIN push_outbox p ON p.notification_id = n.id
             WHERE n.masquee_le IS NULL AND n.utilisateur_id = ? AND n.acteur_id = ? AND n.type = 'trajet_conducteur' ORDER BY n.id",
            [$driver, $passenger],
        );
        self::assertCount(2, $messages);
        self::assertStringContainsString('Camille Test', $messages[0]);
        self::assertStringContainsString('aller du ', $messages[0]);
        self::assertStringContainsString('retour du ', $messages[1]);
    }

    public function testPassengerCanInviteWithinRemainingCapacityOnBothLegs(): void
    {
        $passenger = $this->teacher(false);
        $driver = $this->teacher();
        $guest = $this->teacher();
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($passenger));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertCount(1, $page->filter('#proposal-invitees input[value="' . $guest . '"]'));
        $form = $page
            ->selectButton('Enregistrer le covoiturage')
            ->form(['role' => 'passenger', 'direction' => 'aller_retour']);
        $data = ['driver_id' => $driver, 'note' => ' Près du quai '] + $form->getPhpValues();
        $legacy = $data;
        unset($legacy['recipient']);
        $browser->request('POST', $form->getUri(), $legacy);
        self::assertSame([], $this->rides->myRides($driver));
        $browser->request('POST', $form->getUri(), ['note' => str_repeat('é', 301)] + $data);
        self::assertSame([], $this->rides->myRides($driver));
        foreach ([[1, $guest], [9, $guest], [2, $driver], [2, $passenger]] as [$capacity, $invalid]) {
            $browser->request('POST', $form->getUri(), ['capacity' => $capacity, 'invitees' => [$invalid]] + $data);
            self::assertSame(303, $browser->getResponse()->getStatusCode());
            self::assertSame([], $this->rides->myRides($driver));
        }
        $browser->request('POST', $form->getUri(), ['capacity' => 2, 'invitees' => [$guest]] + $data);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertCount(2, $this->rides->myRides($passenger));
        foreach ($this->rides->myRides($driver) as $trip) {
            self::assertSame('Près du quai', $trip['note']);
            self::assertSame($passenger, (int) $trip['auteur_note_id']);
            self::assertSame(0, (int) $trip['available']);
            self::assertCount(1, $trip['passengers']);
            self::assertCount(1, $trip['invitees']);
        }
        foreach ([$guest => 'trajet_invitation', $driver => 'trajet_conducteur'] as $recipient => $type) {
            $messages = $this->database->fetchFirstColumn(
                'SELECT contenu FROM notification WHERE utilisateur_id = ? AND acteur_id = ? AND type = ? ORDER BY id',
                [$recipient, $passenger, $type],
            );
            self::assertCount(2, $messages);
            self::assertStringContainsString('aller du ', $messages[0]);
            self::assertStringContainsString('retour du ', $messages[1]);
        }
    }

    public function testProposalRequiresAnExplicitRoleAndAnActiveRegisteredDriver(): void
    {
        $passenger = $this->teacher(false);
        $driver = $this->teacher(false);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($passenger));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertSame('Créer un covoiturage', $page->filter('[data-propose]')->text());
        self::assertSame('Créer un covoiturage', $page->filter('#dialog-title')->text());
        self::assertCount(2, $page->filter('.proposal-role input[required]'));
        self::assertCount(0, $page->filter('.proposal-role input[checked], input[value="external"]'));
        self::assertStringContainsString('Je n’ai pas de voiture', $page->filter('.proposal-role')->text());
        self::assertCount(1, $page->filter('#proposal-drivers input[value="' . $driver . '"] + span .person'));
        $form = $page->selectButton('Enregistrer le covoiturage')->form(['direction' => 'aller']);
        $data = $form->getPhpValues();
        unset($data['role'], $data['driver_id']);
        $this->database->update('utilisateur', ['suspendu_le' => gmdate('Y-m-d H:i:s')], ['id' => $driver]);
        foreach (
            [
                [],
                ['role' => 'passenger'],
                ['role' => 'passenger', 'driver_id' => 'external'],
                ['role' => 'passenger', 'driver_id' => $driver],
            ]
            as $fields
        ) {
            $browser->request('POST', $form->getUri(), $fields + $data);
            self::assertSame(303, $browser->getResponse()->getStatusCode());
            self::assertSame([], $this->rides->myRides($passenger));
        }
    }

    public function testPassengerCannotAssignSelfOrBusyDriverOrBookTwice(): void
    {
        $driver = $this->teacher(false);
        $passenger = $this->teacher(false);
        $this->rides->proposeAsPassenger($passenger, $driver, $this->date, 'aller', '07:15', '', 1);
        $other = $this->teacher(false);
        foreach ([[$other, $other], [$other, $driver], [$passenger, $other]] as [$creator, $owner]) {
            try {
                $this->rides->proposeAsPassenger($creator, $owner, $this->date, 'aller_retour', '07:15', '17:15', 2);
                self::fail('Cette proposition devait être refusée.');
            } catch (\DomainException) {
                self::assertSame([], $this->rides->myRides($other));
            }
        }
        self::assertCount(1, $this->rides->myRides($driver));
    }

    public function testRoundTripWithoutAdeAcceptsEightPlaces(): void
    {
        $driver = $this->teacher(false);
        $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 8);
        self::assertSame([8, 8], array_map('intval', array_column($this->rides->myRides($driver), 'available')));
    }

    public function testRoundTripReturnConflictCreatesNeitherDirection(): void
    {
        $driver = $this->teacher();
        $other = $this->teacher();
        $existing = $this->rides->propose($other, $this->date, 'retour', '18:00', 2);
        $this->rides->changeReservation($driver, $existing, true);
        try {
            $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 2);
            self::fail('Le conflit retour doit empêcher la paire.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('déjà un trajet actif', $error->getMessage());
        }
        self::assertSame(
            0,
            (int) $this->database->fetchOne('SELECT COUNT(*) FROM trajet WHERE conducteur_id = ?', [$driver]),
        );
        self::assertNull($this->database->fetchOne('SELECT groupe_aller_retour FROM trajet WHERE id = ?', [$existing]));
    }

    public function testInvalidRoundTripInputsAndInactiveAccountNeverInsert(): void
    {
        $driver = $this->teacher();
        foreach (
            [
                [$this->date, '07:15', '07:15', 2],
                [$this->date, '17:15', '07:15', 2],
                [$this->date, 'invalid', '17:15', 2],
                [$this->date, '07:15', '25:00', 2],
                ['2020-01-01', '07:15', '17:15', 2],
                ['2099-02-30', '07:15', '17:15', 2],
                [$this->date, '07:15', '17:15', 0],
                [$this->date, '07:15', '17:15', 9],
            ]
            as [$date, $time, $returnTime, $capacity]
        ) {
            try {
                $this->rides->proposeRoundTrip($driver, $date, $time, $returnTime, $capacity);
                self::fail('Une paire invalide doit être refusée.');
            } catch (\DomainException) {
                self::assertSame(
                    0,
                    (int) $this->database->fetchOne('SELECT COUNT(*) FROM trajet WHERE conducteur_id = ?', [$driver]),
                );
            }
        }
        $this->database->update('utilisateur', ['suspendu_le' => gmdate('Y-m-d H:i:s')], ['id' => $driver]);
        try {
            $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 2);
            self::fail('Un compte suspendu doit être refusé.');
        } catch (\DomainException) {
            self::assertSame(
                0,
                (int) $this->database->fetchOne('SELECT COUNT(*) FROM trajet WHERE conducteur_id = ?', [$driver]),
            );
        }
    }

    public function testRoundTripHttpCsrfAndAssociatedCards(): void
    {
        $driver = $this->teacher();
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($driver));
        $browser->request('POST', '/trajets/proposer', [
            '_csrf_token' => 'invalid',
            'date' => $this->date,
            'direction' => 'aller_retour',
            'departure' => '07:15',
            'return_time' => '17:15',
            'capacity' => '2',
        ]);
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        self::assertSame(
            0,
            (int) $this->database->fetchOne('SELECT COUNT(*) FROM trajet WHERE conducteur_id = ?', [$driver]),
        );
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertSame(1, $page->filter('#form option[value="aller_retour"]')->count());
        self::assertSame(1, $page->filter('#return-time-field input[name="return_time"]')->count());
        $token = $page->filter('#form input[name="_csrf_token"]')->attr('value');
        $browser->request('POST', '/trajets/proposer', [
            '_csrf_token' => $token,
            'role' => 'driver',
            'date' => $this->date,
            'direction' => 'aller_retour',
            'departure' => '07:15',
            'return_time' => '17:15',
            'capacity' => '2',
        ]);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        $page = $browser->followRedirect();
        self::assertStringContainsString(
            'Vos covoiturages aller et retour ont été publiés',
            $browser->getResponse()->getContent(),
        );
        self::assertCount(1, $page->filter('#calendar-rides-list > .ride-group'));
        self::assertCount(2, $page->filter('.ride-group .car-top'));
        self::assertStringContainsString('17 h 15', $page->filter('.ride-group')->text());
        $page = $browser->request('GET', '/trajets');
        self::assertStringContainsString(
            'Retour associé à 17 h 15',
            $page->filter('.ride-round-trip')->first()->text(),
        );
    }

    public function testViewerTolerancesChangePresenceAndOfferOrderWithoutBlockingZeroScores(): void
    {
        $viewer = $this->teacher();
        $morningPeer = $this->teacher();
        $eveningPeer = $this->teacher();
        $this->database->executeStatement(
            'UPDATE creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id SET c.debut_utc = DATE_ADD(c.debut_utc, INTERVAL 30 MINUTE) WHERE a.utilisateur_id = ? AND c.uid_ical = ?',
            [$morningPeer, 'fixture-' . $morningPeer . '-0'],
        );
        $this->database->executeStatement(
            'UPDATE creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id SET c.fin_utc = DATE_ADD(c.fin_utc, INTERVAL 30 MINUTE) WHERE a.utilisateur_id = ? AND c.uid_ical = ?',
            [$eveningPeer, 'fixture-' . $eveningPeer . '-1'],
        );
        $morningOffer = $this->rides->propose($morningPeer, $this->date, 'aller', '07:15', 2);
        $eveningOffer = $this->rides->propose($eveningPeer, $this->date, 'retour', '17:00', 2);
        $this->database->update(
            'utilisateur',
            ['attente_max_aller' => 30, 'attente_max_retour' => 120],
            ['id' => $viewer],
        );
        $presence = $this->rides->presence($this->date, $viewer);
        self::assertSame([$viewer, $eveningPeer, $morningPeer], array_keys($presence));
        self::assertSame(0, $presence[$morningPeer]['comparison']['morning_score']);
        self::assertSame(85, $presence[$eveningPeer]['comparison']['evening_score']);
        self::assertSame(30, $presence[$morningPeer]['comparison']['morning_gap']);
        self::assertSame(30, $presence[$eveningPeer]['comparison']['evening_gap']);
        $offers = $this->rides->offers($this->date, $viewer, $presence);
        self::assertSame([$eveningOffer, $morningOffer], array_map('intval', array_column($offers, 'id')));
        self::assertSame([85, 0], array_column($offers, 'score'));
        self::assertSame([true, false], array_column($offers, 'recommended'));
        $this->database->update(
            'utilisateur',
            ['attente_max_aller' => 120, 'attente_max_retour' => 30],
            ['id' => $viewer],
        );
        $presence = $this->rides->presence($this->date, $viewer);
        self::assertSame([$viewer, $morningPeer, $eveningPeer], array_keys($presence));
        $offers = $this->rides->offers($this->date, $viewer);
        self::assertSame([$morningOffer, $eveningOffer], array_map('intval', array_column($offers, 'id')));
        self::assertSame([85, 0], array_column($offers, 'score'));
        self::assertSame([true, false], array_column($offers, 'recommended'));
        self::assertSame(95, $this->rides->presence($this->date, $morningPeer)[$viewer]['comparison']['morning_score']);
        self::assertSame(95, $this->rides->presence($this->date, $eveningPeer)[$viewer]['comparison']['evening_score']);
        self::assertTrue($this->rides->changeReservation($viewer, $eveningOffer, true));
        self::assertSame(
            1,
            (int) $this->database->fetchOne(
                "SELECT COUNT(*) FROM reservation WHERE trajet_id = ? AND passager_id = ? AND statut = 'active'",
                [$eveningOffer, $viewer],
            ),
        );
    }

    public function testEqualScoresUseDeterministicPresenceAndOfferTies(): void
    {
        $viewer = $this->teacher();
        $first = $this->teacher();
        $second = $this->teacher();
        foreach ([$first => 15, $second => -15] as $id => $minutes) {
            $this->database->executeStatement(
                'UPDATE creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id SET c.debut_utc = TIMESTAMPADD(MINUTE, ?, c.debut_utc) WHERE a.utilisateur_id = ? AND c.uid_ical = ?',
                [$minutes, $id, 'fixture-' . $id . '-0'],
            );
        }
        $secondTrip = $this->rides->propose($second, $this->date, 'aller', '07:15', 2);
        $firstTrip = $this->rides->propose($first, $this->date, 'aller', '07:15', 2);
        self::assertSame([$viewer, $first, $second], array_keys($this->rides->presence($this->date, $viewer)));
        $offers = $this->rides->offers($this->date, $viewer);
        self::assertSame([$secondTrip, $firstTrip], array_map('intval', array_column($offers, 'id')));
        self::assertSame([98, 98], array_column($offers, 'score'));
        self::assertSame([true, false], array_column($offers, 'recommended'));
        self::assertSame($offers, $this->rides->offers($this->date, $viewer));
    }

    public function testNoAdeMeansNoComparisonOrRecommendation(): void
    {
        $driver = $this->teacher();
        $absent = $this->teacher(false);
        $this->rides->propose($driver, $this->date, 'aller', '07:15', 1);
        $presence = $this->rides->presence($this->date, $absent);
        self::assertNull($presence[$driver]['comparison']);
        $offers = $this->rides->offers($this->date, $absent);
        self::assertCount(1, $offers);
        self::assertNull($offers[0]['comparison']);
        self::assertSame(-1, $offers[0]['score']);
        self::assertFalse($offers[0]['recommended']);
    }

    public function testElapsedDepartureRejectsSingleAndPairedInsertionsAtomically(): void
    {
        foreach ([false, true] as $paired) {
            foreach ($paired ? [3, 4, 6, 8] : [2, 3] as $expireOnCall) {
                $driver = $this->teacher();
                $calls = 0;
                $services = $this->kernel->getContainer()->get('test.service_container');
                $rides = new RideService(
                    new \App\Service\Persistence\OrmStore($this->kernel->getContainer()->get('doctrine')),
                    $services->get(NotificationService::class),
                    function () use (&$calls, $expireOnCall): \DateTimeImmutable {
                        return new \DateTimeImmutable(
                            $this->date . (++$calls >= $expireOnCall ? ' 08:00' : ' 07:59'),
                            new \DateTimeZone('Europe/Paris'),
                        );
                    },
                );
                try {
                    if ($paired) {
                        $rides->proposeRoundTrip($driver, $this->date, '08:00', '17:00', 2);
                    } else {
                        $rides->propose($driver, $this->date, 'aller', '08:00', 2);
                    }
                    self::fail('A departure elapsed while acquiring locks must be rejected.');
                } catch (\DomainException $error) {
                    self::assertStringContainsString('à venir', $error->getMessage());
                }
                self::assertSame(
                    0,
                    (int) $this->database->fetchOne('SELECT COUNT(*) FROM trajet WHERE conducteur_id = ?', [$driver]),
                );
            }
        }
    }

    public function testCalendarAxisKeepsHalfHourMidpointAndWholeHourFormat(): void
    {
        $driver = $this->teacher();
        $this->teacher();
        $this->database->executeStatement(
            'UPDATE creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id SET c.fin_utc = DATE_ADD(c.fin_utc, INTERVAL 1 HOUR) WHERE a.utilisateur_id = ? AND c.uid_ical = ?',
            [$driver, 'fixture-' . $driver . '-1'],
        );
        $browser = new KernelBrowser($this->kernel);
        $browser->loginUser($this->securityUser($driver));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertSame(200, $browser->getResponse()->getStatusCode());
        $axes = $page->filter('.presence-row > .presence-axis');
        self::assertCount(2, $axes);
        foreach ($axes as $axis) {
            self::assertSame(
                ['8 h', '12 h 30', '17 h'],
                (new Crawler($axis))->filter('span')->each(static fn(Crawler $label): string => $label->text()),
            );
        }
        $delay = $page->filter('.presence-axis + .presence-track .presence-delay');
        self::assertCount(1, $delay);
        self::assertSame('16', $delay->attr('y'));
        self::assertSame('11', $delay->attr('height'));
        $label = new \ReflectionMethod(RideCalendar::class, 'axisLabel');
        self::assertSame('8 h', $label->invoke(null, 480));
        self::assertSame('17 h', $label->invoke(null, 1020));
        self::assertSame('24 h', $label->invoke(null, 1440));
    }

    public function testCalendarShowsContinuousPresenceAndEstimatedArrival(): void
    {
        $viewer = $this->teacher();
        $driver = $this->teacher();
        $this->rides->propose($driver, $this->date, 'aller', '07:15', 2);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($viewer));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        $week = $page->filter('#week-range time');
        $selected = new \DateTimeImmutable($this->date);
        $monday = $selected->modify('-' . ((int) $selected->format('N') - 1) . ' days');
        self::assertSame($monday->format('Y-m-d'), $week->first()->attr('datetime'));
        self::assertSame($monday->modify('+6 days')->format('Y-m-d'), $week->last()->attr('datetime'));
        self::assertSame('Semaine', $page->filter('#date-options summary')->text());
        self::assertSame('Aujourd’hui', $page->filter('.calendar-toolbar #today')->text());
        self::assertSame($this->date, $page->filter('.calendar-week-days button[aria-pressed="true"]')->attr('value'));
        self::assertSame($this->date, $page->filter('[data-ride-day]')->attr('data-ride-day'));
        $timeline = $page->filter('.presence-self .presence-track');
        $span = $timeline->filter('.presence-span');
        self::assertCount(1, $span);
        self::assertSame('27', $span->attr('height'));
        self::assertCount(0, $timeline->filter('.presence-course'));
        self::assertStringNotContainsString('Cours de', $page->filter('.presence-self')->text());
        $arrivals = $page->filter('.ride-arrival time');
        self::assertCount(1, $arrivals);
        self::assertSame('07 h 50', $arrivals->text());
        self::assertSame('07 h 15', $page->filter('.ride-departure time')->text());
        self::assertStringContainsString('(35 min)', $page->filter('.ride-arrival')->text());
        self::assertSame('Places restantes · 2', $page->filter('.ride-places')->text());

        $empty = $page->filter('.calendar-week-days button[aria-pressed="false"]')->first()->attr('value');
        $page = $browser->request('GET', '/calendrier?date=' . $empty);
        self::assertSame($empty, $page->filter('.calendar-week-days button[aria-pressed="true"]')->attr('value'));
        self::assertStringContainsString(
            'Aucune présence planifiée pour cette date',
            $page->filter('#presence')->text(),
        );
        self::assertStringContainsString('Aucun covoiturage proposé pour cette date', $page->filter('#rides')->text());
        self::assertCount((int) $this->rides->isUpcoming($empty, '23:59'), $page->filter('[data-propose]'));
    }

    public function testWeekDatesAndCreationWithoutCourses(): void
    {
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->request('GET', '/calendrier?vue=planning');
        self::assertTrue($browser->getResponse()->isRedirect());
        $browser->loginUser($this->securityUser($this->teacher(false)));
        $page = $browser->request('GET', '/calendrier');
        self::assertSame('Semaine', $page->filter('#date-options summary')->text());
        self::assertCount(7, $page->filter('.calendar-week-days button'));
        self::assertCount(1, $page->filter('#presence'));
        self::assertCount(0, $page->filter('.ride-week'));
        $page = $browser->click($page->selectLink('Planning')->link());
        self::assertSame('Planning', $page->filter('#date-options summary')->text());
        foreach (['#prev', '#next', '#today'] as $link) {
            self::assertStringContainsString('vue=planning', $page->filter($link)->attr('href'));
        }
        self::assertSame(
            $this->rides->now()->modify('monday this week')->format('Y-m-d'),
            $page->filter('.week-heading time')->first()->attr('datetime'),
        );
        foreach (
            [
                '2020-12-31' => ['2020-12-28', '2021-01-03'],
                '2025-03-30' => ['2025-03-24', '2025-03-30'],
                '2025-10-26' => ['2025-10-20', '2025-10-26'],
            ]
            as $date => [$start, $end]
        ) {
            $page = $browser->request('GET', '/calendrier?vue=planning&date=' . $date);
            $times = $page->filter('.week-heading time');
            self::assertCount(7, $times);
            self::assertSame($start, $times->first()->attr('datetime'));
            self::assertSame($end, $times->last()->attr('datetime'));
            self::assertCount(0, $page->filter('.week-create'));
        }
        $this->date = '2099-12-29';
        $tuesday = $this->teacher();
        $this->date = '2099-12-30';
        $wednesday = $this->teacher();
        $page = $browser->request('GET', '/calendrier?vue=planning&date=2099-12-31');
        self::assertStringContainsString('Aucun covoiturage', $page->filter('.week-column')->first()->text());
        $link = $page->filter('.week-create')->first()->link();
        self::assertStringContainsString('creer=1', $link->getUri());
        $day = $browser->click($link);
        self::assertSame(
            $page->filter('.week-heading time')->first()->attr('datetime'),
            $day->filter('[data-propose]')->attr('data-propose'),
        );
        self::assertCount(0, $day->filter('#proposal-invitees input'));
        foreach (['2099-12-29' => $tuesday, '2099-12-30' => $wednesday] as $date => $candidate) {
            $link = $page->filter(sprintf('.week-create[href*="date=%s"]', $date))->link();
            self::assertStringContainsString('creer=1', $link->getUri());
            $day = $browser->click($link);
            self::assertSame($date, $day->filter('[data-propose]')->attr('data-propose'));
            $invitees = $day->filter('#proposal-invitees input');
            self::assertCount(1, $invitees);
            self::assertSame((string) $candidate, $invitees->attr('value'));
        }
    }

    public function testWeekAndDayReleaseOnlyPendingSeatsAtEachDeparture(): void
    {
        $this->date = '2026-10-25';
        $now = new \DateTimeImmutable('2026-10-25T00:30:00Z');
        $calls = 0;
        $rides = new RideService(
            new OrmStore($this->kernel->getContainer()->get('doctrine')),
            $this->kernel->getContainer()->get('test.service_container')->get(NotificationService::class),
            static function () use (&$now, &$calls): \DateTimeImmutable {
                ++$calls;
                return $now;
            },
        );
        $driver = $this->teacher();
        $guest = $this->teacher();
        $declined = $this->teacher();
        $passenger = $this->teacher();
        $trips = $rides->proposeRoundTrip($driver, $this->date, '02:15', '17:00', 2, [$guest, $declined]);
        foreach ($trips as $trip) {
            self::assertTrue($rides->changeReservation($declined, $trip, false, invitation: true));
            self::assertTrue($rides->changeReservation($passenger, $trip, true));
        }
        $cases = [
            '00:30:00' => [[0, 0], []],
            '01:15:00' => [[1, 0], ['aller']],
            '01:15:01' => [[1, 0], ['aller']],
            '16:00:00' => [[1, 1], ['aller', 'retour']],
        ];
        foreach ($cases as $utc => [$expected, $directions]) {
            $now = new \DateTimeImmutable($this->date . 'T' . $utc . 'Z');
            $week = $rides->week($this->date, $this->date, $guest, $now)['offers'][$this->date];
            $day = array_column($rides->offers($this->date, $guest), null, 'id');
            self::assertSame($expected, array_column($week, 'available'));
            foreach ($week as $offer) {
                self::assertSame($day[$offer['id']]['available'], $offer['available']);
                self::assertArrayNotHasKey('note', $offer);
                self::assertArrayNotHasKey('invitees', $offer);
                self::assertArrayNotHasKey('passengers', $offer);
            }
            $calls = 0;
            $calendar = (new RideCalendar($rides))->build($guest, $this->date, 'jour', '', '');
            self::assertSame($directions, array_values($calendar['day']['proposalDirections']));
            self::assertSame(1, $calls);
        }
    }

    public function testWeekKeepsAllCandidateRowsAndSharesOneWaitPattern(): void
    {
        $this->date = '2099-12-28';
        $viewer = $this->teacher();
        $withoutAde = $this->teacher(false);
        $this->database->update('utilisateur', ['attente_max_aller' => 15], ['id' => $viewer]);
        for ($i = 0; $i < 98; ++$i) {
            $id = $this->teacher();
            $this->database->executeStatement(
                'UPDATE creneau_cours SET debut_utc = DATE_ADD(debut_utc, INTERVAL 60 MINUTE) WHERE uid_ical = ?',
                ['fixture-' . $id . '-0'],
            );
        }
        $this->database->update('utilisateur', ['prenom' => 'A & "B"', 'avatar' => 'fixture'], ['id' => $id]);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($viewer));
        $page = $browser->request('GET', '/calendrier?vue=semaine&date=' . $this->date);
        $html = $browser->getResponse()->getContent();
        if (getenv('MEASURE_CALENDAR')) {
            fprintf(STDERR, "Semaine en octets, brut %d, gzip %d\n", strlen($html), strlen(gzencode($html, 6)));
        }
        self::assertCount(99, $page->filter('.presence-row'));
        self::assertCount(98, $page->filter('#proposal-invitees input'));
        $lists = ['#proposal-drivers', '#proposal-invitees'];
        foreach ($lists as $list) {
            self::assertCount(
                98,
                $page->filter(
                    $list . ' label[data-score-aller="0"][data-score-retour="100"][data-score-aller_retour="50"]',
                ),
            );
        }
        self::assertCount(
            1,
            $page->filter('#proposal-drivers label[data-score-aller=""] input[value="' . $withoutAde . '"]'),
        );
        self::assertSame(
            'A & "B" Test',
            $page->filter('#proposal-drivers input[value="' . $id . '"]')->attr('data-name'),
        );
        self::assertCount(1, $page->filter('#proposal-invitees img.account-avatar'));
        self::assertCount(97, $page->filter('#proposal-invitees .person-initials'));
        self::assertCount(1, $page->filter('#presence pattern'));
        self::assertCount(98, $page->filter('.presence-track .presence-delay[fill="url(#presence-wait)"]'));

        $this->rides->propose($id, $this->date, 'aller', '07:15', 2);
        $page = $browser->request('GET', '/calendrier?vue=semaine&date=' . $this->date);
        foreach ($lists as $list) {
            $label = $page
                ->filter($list . ' input[value="' . $id . '"]')
                ->ancestors()
                ->first();
            self::assertNull($label->attr('data-score-aller'));
            self::assertSame('100', $label->attr('data-score-retour'));
            self::assertNull($label->attr('data-score-aller_retour'));
        }
    }

    public function testWeekGroupsPublicOffersAndMatchesDayInThreeQueries(): void
    {
        $this->date = '2099-12-28';
        $sunday = '2100-01-03';
        $viewer = $this->teacher();
        $driver = $this->teacher();
        $guest = $this->teacher();
        $this->database->update('utilisateur', ['attente_max_aller' => 15], ['id' => $viewer]);
        $this->database->executeStatement(
            'UPDATE creneau_cours SET debut_utc = DATE_ADD(debut_utc, INTERVAL 60 MINUTE) WHERE uid_ical = ?',
            ['fixture-' . $driver . '-0'],
        );
        $this->rides->propose($driver, $this->date, 'aller', '07:15', 1, [$guest], 'Note confidentielle');
        $this->rides->propose($driver, $this->date, 'retour', '17:15', 2);
        $this->rides->propose($this->teacher(false), $this->date, 'aller', '09:15', 2);
        $hidden = $this->teacher();
        $this->rides->propose($hidden, $this->date, 'aller', '09:30', 1);
        $this->database->update('utilisateur', ['suspendu_le' => gmdate('Y-m-d H:i:s')], ['id' => $hidden]);
        $cancelled = $this->teacher();
        $this->rides->cancel($cancelled, $this->rides->propose($cancelled, $this->date, 'aller', '09:45', 1));
        $this->rides->propose($driver, $sunday, 'aller', '08:30', 1);
        $day = array_column($this->rides->offers($this->date, $viewer), null, 'id');
        $count = fn() => (int) $this->database->fetchAssociative("SHOW SESSION STATUS LIKE 'Com_select'")['Value'];
        $before = $count();
        $week = $this->rides->week($this->date, $sunday, $viewer, $this->rides->now());
        self::assertSame(3, $count() - $before);
        $before = $count();
        (new RideCalendar($this->rides))->build($viewer, $this->date, 'planning', '', '');
        self::assertSame(3, $count() - $before);
        $before = $count();
        (new RideCalendar($this->rides))->build($viewer, $this->date, 'jour', '', '');
        self::assertSame(6, $count() - $before);
        self::assertCount(3, $week['offers'][$this->date]);
        self::assertCount(1, $week['offers'][$sunday]);
        self::assertSame($driver, (int) $week['offers'][$sunday][0]['conducteur_id']);
        foreach ($week['offers'][$this->date] as $offer) {
            self::assertSame($day[$offer['id']]['score'], $offer['score'] ?? -1);
            self::assertSame($day[$offer['id']]['available'], $offer['available']);
        }
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($viewer));
        $page = $browser->request('GET', '/calendrier?vue=planning&date=' . $this->date);
        self::assertCount(0, $page->filter('#presence, #dialog, .ride-week form'));
        self::assertStringNotContainsString('Note confidentielle', $page->html());
        self::assertCount(3, $page->filter('.week-offer'));
        $sundayCards = $page->filter('.weekday-0 .week-offer');
        self::assertCount(1, $sundayCards);
        self::assertCount(1, $sundayCards->filter('.week-leg'));
        self::assertStringContainsString('08:30', $sundayCards->text());
        self::assertStringContainsString('date=' . $sunday, $sundayCards->attr('href'));
        $cards = $page->filter('.weekday-1 .week-offer');
        self::assertCount(2, $cards);
        self::assertCount(2, $cards->first()->filter('.week-leg'));
        self::assertSame('CT', $cards->first()->filter('.person-initials')->text());
        self::assertStringContainsString('Complet', $cards->first()->text());
        self::assertStringContainsString('Compatibilité 0 %', $cards->first()->text());
        self::assertStringContainsString('Compatibilité indisponible', $cards->last()->text());
        $detail = $browser->click($cards->first()->link());
        self::assertCount(1, $detail->filter('#presence'));
        self::assertSame($this->date, $detail->filter('[data-ride-day]')->attr('data-ride-day'));
    }

    public function testCalendarSupportsDayWeekMonthAndCustomPeriods(): void
    {
        $this->date = $this->rides->now()->format('Y-m-d');
        $viewer = $this->teacher();
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($viewer));

        $page = $browser->request('GET', '/calendrier');
        self::assertCount(7, $page->filter('.calendar-week-days button'));
        self::assertCount(1, $page->filter('#presence-title'));
        $selected = '.calendar-week-days [aria-pressed="true"]';
        self::assertSame($this->date, $page->filter($selected)->attr('value'));
        self::assertCount(1, $page->filter('#presence .presence-self'));
        $week = $browser->request('GET', '/calendrier?vue=semaine&date=' . $this->date);
        self::assertSame($page->filter($selected)->attr('value'), $week->filter($selected)->attr('value'));
        self::assertSame($page->filter('#presence')->text(), $week->filter('#presence')->text());

        $page = $browser->request('GET', '/calendrier?date=2026-11-19&vue=semaine');
        self::assertSame(
            ['Jour', 'Semaine', 'Planning', 'Mois', 'Personnalisé'],
            $page->filter('.calendar-week-menu a')->each(static fn($link) => $link->text()),
        );
        self::assertCount(7, $page->filter('.calendar-week-days button'));
        self::assertCount(1, $page->filter('.calendar-week-days .weekday-4'));

        $page = $browser->request('GET', '/calendrier?date=2026-11-19&vue=jour');
        self::assertCount(1, $page->filter('#week-range time'));
        self::assertCount(0, $page->filter('.calendar-week-days'));
        self::assertStringContainsString('date=2026-11-20', $page->filter('#next')->attr('href'));

        $page = $browser->request('GET', '/calendrier?date=2026-11-19&vue=mois');
        self::assertCount(30, $page->filter('.calendar-week-days.is-month button'));
        self::assertStringContainsString('date=2026-12-01', $page->filter('#next')->attr('href'));

        $page = $browser->request('GET', '/calendrier?date=2026-11-19&vue=personnalise&du=2026-12-16&au=2026-12-20');
        self::assertCount(5, $page->filter('.calendar-week-days button'));
        self::assertSame('2026-12-16', $page->filter('.calendar-week-days [aria-pressed="true"]')->attr('value'));
        self::assertStringContainsString('du=2026-12-21', $page->filter('#next')->attr('href'));
    }

    public function testCalendarShowsOnlyActionsAvailableToTheViewer(): void
    {
        $viewer = $this->teacher();
        $absent = $this->teacher(false);
        $driver = $this->teacher();
        $otherDriver = $this->teacher();
        $accepted = $this->rides->propose($driver, $this->date, 'aller', '07:15', 3);
        $this->rides->propose($otherDriver, $this->date, 'aller', '07:30', 2);
        $this->rides->propose($otherDriver, $this->date, 'retour', '17:15', 2);
        $this->rides->changeReservation($viewer, $accepted, true);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($viewer));

        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertCount(1, $page->filter('.ride-group-join > button'));
        self::assertCount(1, $page->filter('.ride-group-join option[value="retour"]'));
        self::assertCount(0, $page->filter('.ride-group-join option[value="aller"]'));
        self::assertCount(1, $page->selectButton('Quitter le trajet'));
        self::assertCount(1, $page->filter('.ride-header > #ride-title'));
        self::assertCount(1, $page->filter('.ride-header .ride-propose > [data-propose]'));
        self::assertCount(1, $page->filter('.ride-header + #rides > .ride-day-list'));
        self::assertCount(1, $page->filter('.ride.in-crew .car-seat:nth-child(4).unavailable'));
        self::assertCount(1, $page->filter('.ride.in-crew .car-seat:nth-child(5):not(.unavailable)'));
        self::assertCount(2, $page->filter('.ride-day-list + .ride-carousel-controls button'));
        self::assertSame(
            ['retour'],
            $page
                ->filter('#dialog select[name="direction"] option')
                ->each(static fn($option) => $option->attr('value')),
        );

        $activeTimes = $page->filter('#dialog input[type="time"]:not([disabled])');
        self::assertCount(1, $activeTimes);
        self::assertSame('departure', $activeTimes->attr('name'));
        self::assertSame('17:15', $activeTimes->attr('value'));
        $form = $page->selectButton('Enregistrer le covoiturage')->form(['role' => 'driver']);
        $browser->submit($form);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame(
            [['sens' => 'retour', 'heure_depart' => '17:15:00']],
            $this->database->fetchAllAssociative(
                'SELECT sens, heure_depart FROM trajet WHERE conducteur_id = ? AND date_locale = ?',
                [$viewer, $this->date],
            ),
        );

        $browser->loginUser($this->securityUser($absent));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertCount(3, $page->selectButton('Rejoindre'));
        self::assertCount(1, $page->filter('.ride-group-join > button'));
        self::assertCount(1, $page->filter('[data-propose]'));
    }

    public function testCalendarProposalPrefillsAndPublishesAFutureDepartureToday(): void
    {
        $services = $this->kernel->getContainer()->get('test.service_container');
        $now = new \DateTimeImmutable($this->date . ' 15:00:00', new \DateTimeZone('Europe/Paris'));
        $services->set(
            RideService::class,
            new RideService(
                $services->get(\App\Service\Persistence\OrmStore::class),
                $services->get(NotificationService::class),
                static fn(): \DateTimeImmutable => $now,
            ),
        );
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $viewer = $this->teacher();
        $browser->loginUser($this->securityUser($viewer));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);

        $departure = $page->filter('#dialog input[name="departure"]');
        self::assertSame('15:05', $departure->attr('value'));
        self::assertSame('15:01', $departure->attr('min'));
        self::assertSame('17:15', $page->filter('#dialog input[name="return_time"]')->attr('value'));
        $browser->submit($page->selectButton('Enregistrer le covoiturage')->form(['role' => 'driver']));
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame(
            '15:05:00',
            $this->database->fetchOne('SELECT heure_depart FROM trajet WHERE date_locale = ? AND sens = ?', [
                $this->date,
                'aller',
            ]),
        );
    }

    public function testClockRollbackKeepsFutureTripsJoinableUntilTheSecondOccurrence(): void
    {
        $this->date = '2026-10-25';
        $now = new \DateTimeImmutable('2026-10-25T00:30:00Z');
        $services = $this->kernel->getContainer()->get('test.service_container');
        $rides = new RideService(
            new \App\Service\Persistence\OrmStore($this->kernel->getContainer()->get('doctrine')),
            $services->get(NotificationService::class),
            static function () use (&$now): \DateTimeImmutable {
                return $now;
            },
        );
        $services->set(RideService::class, $rides);
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $trip = $rides->propose($driver, $this->date, 'aller', '02:15', 2);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($passenger));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertCount(1, $page->selectButton('Rejoindre'));
        self::assertTrue($rides->offers($this->date, $passenger)[0]['recommended']);
        self::assertTrue($rides->changeReservation($passenger, $trip, true));
        $page = $browser->request('GET', '/trajets');
        self::assertCount(1, $page->selectButton('Confirmer mon départ'));

        $now = new \DateTimeImmutable('2026-10-25T01:15:00Z');
        self::assertFalse($rides->offers($this->date, $passenger)[0]['upcoming']);
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertStringContainsString('Trajet terminé', $page->filter('#rides')->text());
        $page = $browser->request('GET', '/trajets');
        self::assertCount(0, $page->selectButton('Confirmer mon départ'));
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

    public function testGroupedBookingRejectsMissingRecipientAndReplacedLeg(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $pair = $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 2);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($passenger));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        $form = $page->selectButton('Confirmer la réservation')->form(['comment' => 'Ancienne sélection']);
        $legacy = $form->getPhpValues();
        unset($legacy['recipient']);
        $browser->request('POST', $form->getUri(), $legacy);
        self::assertSame([], $this->rides->myRides($passenger));
        $this->rides->cancel($driver, $pair['retour']);
        $this->rides->propose($driver, $this->date, 'retour', '18:15', 2);
        $browser->submit($form);
        self::assertSame([], $this->rides->myRides($passenger));
        self::assertSame(
            0,
            (int) $this->database->fetchOne('SELECT COUNT(*) FROM notification WHERE acteur_id = ?', [$passenger]),
        );
        $legacy['comment'] = '';
        $legacy['join_direction'] = 'aller';
        $browser->request('POST', $form->getUri(), $legacy);
        self::assertEquals([$pair['aller']], array_column($this->rides->myRides($passenger), 'id'));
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

    public function testInvitationsHoldSeatsAndNotifyTheDriverOfBothResponses(): void
    {
        $driver = $this->teacher();
        $accepts = $this->teacher();
        $declines = $this->teacher();
        $other = $this->teacher(false);
        $notifications = $this->kernel->getContainer()->get('test.service_container')->get(NotificationService::class);
        $notifications->savePreferences($accepts, false, true, false);

        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($driver));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertCount(1, $page->filter(sprintf('#proposal-invitees input[value="%d"]', $accepts)));
        self::assertCount(0, $page->filter(sprintf('#proposal-invitees input[value="%d"]', $other)));
        $form = $page->selectButton('Enregistrer le covoiturage')->form([
            'role' => 'driver',
            'direction' => 'aller',
            'departure' => '07:15',
            'capacity' => '2',
        ]);
        $browser->request('POST', '/trajets/proposer', [...$form->getPhpValues(), 'invitees' => [$accepts, $declines]]);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        $trip = $this->rides->myRides($driver)[0];
        $tripId = (int) $trip['id'];
        self::assertSame(0, (int) $trip['available']);
        self::assertSame([], $trip['passengers']);
        self::assertCount(2, $trip['invitees']);
        self::assertSame([], $notifications->listForUser($accepts));
        self::assertSame(
            1,
            (int) $this->database->fetchOne(
                "SELECT COUNT(*) FROM ride_mail_outbox m JOIN notification n ON n.id = m.notification_id
             WHERE n.utilisateur_id = ? AND n.type = 'trajet_invitation'",
                [$accepts],
            ),
        );
        self::assertFalse($this->rides->changeReservation($other, $tripId, true, invitation: true));
        try {
            $this->rides->changeReservation($other, $tripId, true);
            self::fail('Une invitation doit bloquer une place.');
        } catch (\DomainException $error) {
            self::assertSame('Toutes les places sont réservées.', $error->getMessage());
        }

        $browser->loginUser($this->securityUser($accepts));
        $page = $browser->request('GET', '/trajets');
        $browser->request('POST', "/trajets/$tripId/accepter", ['_csrf_token' => 'invalid']);
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        $browser->submit(
            $page
                ->filter('#invitations')
                ->selectButton('Accepter')
                ->form(['comment' => 'Sac bleu']),
        );
        self::assertStringContainsString('Sac bleu', $notifications->listForUser($driver)[0]['contenu']);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertFalse($this->rides->changeReservation($accepts, $tripId, true, invitation: true));
        self::assertSame(
            [$accepts],
            array_map('intval', array_column($this->rides->myRides($driver)[0]['passengers'], 'id')),
        );

        $browser->loginUser($this->securityUser($declines));
        $page = $browser->request('GET', '/notifications');
        self::assertSame('/trajets#invitations', $page->selectLink('Voir mes invitations')->attr('href'));
        $page = $browser->request('GET', '/trajets');
        $browser->submit($page->filter('#invitations')->selectButton('Refuser')->form());
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame([], $this->rides->myRides($declines));
        self::assertSame(1, (int) $this->rides->myRides($driver)[0]['available']);
        self::assertEqualsCanonicalizing(
            ['trajet_invitation_acceptee', 'trajet_invitation_refusee'],
            array_column($notifications->listForUser($driver), 'type'),
        );
        self::assertTrue($this->rides->changeReservation($other, $tripId, true));
    }

    public function testRoundTripInvitationsRequireCapacityAndRemainIndependent(): void
    {
        $driver = $this->teacher();
        $invitee = $this->teacher();
        $other = $this->teacher();
        try {
            $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 1, [$invitee, $other]);
            self::fail('La capacité doit être vérifiée avant la publication.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('chaque personne invitée', $error->getMessage());
        }
        self::assertSame([], $this->rides->myRides($driver));

        $pair = $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 1, [$invitee]);
        self::assertTrue($this->rides->changeReservation($invitee, $pair['aller'], true, invitation: true));
        self::assertTrue($this->rides->cancel($driver, $pair['retour']));
        self::assertSame(
            'active',
            $this->database->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ?', [$pair['aller']]),
        );
        self::assertSame(
            'annulee',
            $this->database->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ?', [$pair['retour']]),
        );
    }

    public function testCalendarGroupsSeparatelyPublishedLegsAndReservesBothAtomically(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $other = $this->teacher();
        $this->teacher();
        $this->teacher();
        $outbound = $this->rides->propose($driver, $this->date, 'aller', '07:15', 1);
        $inbound = $this->rides->propose($driver, $this->date, 'retour', '17:15', 1);

        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($passenger));
        $calendar = '/calendrier?date=' . $this->date;
        $page = $browser->request('GET', $calendar);
        self::assertCount(1, $page->filter('#calendar-rides-list > .ride'));
        $card = $page->filter('#covoiturage-' . $outbound);
        self::assertCount(1, $page->filter('.presence-panel > .presence-header > h2#presence-title'));
        self::assertCount(1, $page->filter('.presence-header > .presence-self'));
        self::assertGreaterThanOrEqual(4, $page->filter('.presence-carousel > .presence-row')->count());
        self::assertCount(0, $page->filter('.presence-carousel .presence-self-row'));
        self::assertCount(2, $page->filter('.presence-carousel-controls button'));
        self::assertCount(1, $page->filter('#presence-carousel-position[type="range"]'));
        self::assertCount(0, $page->filter('.presence-colleagues details'));
        self::assertCount(1, $page->filter('#covoiturage-' . $outbound . '.recommended-ride'));
        self::assertCount(2, $card->filter('.car-top'));
        self::assertSame('100 % compatible', $card->filter('.ride-recommendation > span')->last()->text());
        self::assertCount(1, $page->filter('.presence-card-status[href="#covoiturage-' . $outbound . '"]'));
        self::assertSame(
            ['aller_retour', 'aller', 'retour'],
            $card
                ->filter('select[name="join_direction"] option')
                ->each(static fn(Crawler $option) => $option->attr('value')),
        );
        $form = $card->selectButton('Confirmer la réservation')->form(['join_direction' => 'aller_retour']);

        self::assertTrue($this->rides->changeReservation($other, $inbound, true));
        $browser->submit($form);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame([], $this->rides->myRides($passenger));
        $page = $browser->followRedirect();
        self::assertCount(1, $page->filter('.ride-group-join option[value="aller"]'));
        self::assertCount(0, $page->filter('.ride-group-join option[value="aller_retour"]'));

        self::assertTrue($this->rides->changeReservation($other, $inbound, false));
        $page = $browser->request('GET', $calendar);
        $browser->submit($page->selectButton('Confirmer la réservation')->form(['join_direction' => 'aller_retour']));
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertEqualsCanonicalizing(
            [$outbound, $inbound],
            array_map('intval', array_column($this->rides->myRides($passenger), 'id')),
        );
        $page = $browser->followRedirect();
        self::assertCount(1, $page->filter('#covoiturage-' . $outbound . '.ride-group-joined:not(.recommended-ride)'));

        self::assertTrue($this->rides->changeReservation($passenger, $inbound, false));
        $card = $browser->request('GET', $calendar)->filter('#covoiturage-' . $outbound);
        self::assertCount(1, $card->filter('.ride-group:not(.ride-group-joined)'));
        self::assertCount(1, $card->filter('.ride-leg.in-crew'));
        self::assertCount(1, $card->selectButton('Rejoindre le retour'));
    }

    private function securityUser(int $id): User
    {
        $row = $this->database->fetchAssociative('SELECT email, mot_de_passe_hash FROM utilisateur WHERE id = ?', [
            $id,
        ]);

        return new User($id, $row['email'], 'Camille Test', 'ROLE_ENSEIGNANT', $row['mot_de_passe_hash']);
    }

    private function teacher(bool $present = true): int
    {
        static $hash = null;
        $now = gmdate('Y-m-d H:i:s');
        $this->database->insert('utilisateur', [
            'email' => bin2hex(random_bytes(8)) . '@example.invalid',
            'prenom' => 'Camille',
            'nom' => 'Test',
            'mot_de_passe_hash' => ($hash ??= password_hash('test-fixture', PASSWORD_DEFAULT)),
            'role' => 'ROLE_ENSEIGNANT',
            'email_verifie_le' => $now,
            'approuve_le' => $now,
            'cree_le' => $now,
            'notifications_email' => 0,
        ]);
        $id = (int) $this->database->lastInsertId();
        if ($present) {
            $this->database->insert('calendrier_ade', [
                'utilisateur_id' => $id,
                'url_ical_chiffree' => 'fixture',
                'statut_sync' => 'reussi',
            ]);
            $calendar = (int) $this->database->lastInsertId();
            foreach ([['08:00', '12:00'], ['14:00', '16:00']] as $index => [$start, $end]) {
                $from = new \DateTimeImmutable($this->date . ' ' . $start, new \DateTimeZone('Europe/Paris'));
                $until = new \DateTimeImmutable($this->date . ' ' . $end, new \DateTimeZone('Europe/Paris'));
                $this->database->insert('creneau_cours', [
                    'calendrier_id' => $calendar,
                    'uid_ical' => 'fixture-' . $id . '-' . $index,
                    'identifiant_occurrence' => 'once',
                    'date_locale' => $this->date,
                    'debut_utc' => $from->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                    'fin_utc' => $until->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                ]);
            }
        }

        return $id;
    }
}

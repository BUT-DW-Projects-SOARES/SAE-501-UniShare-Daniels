<?php

namespace App\Tests\Functional\Covoiturage;

use App\Service\Ade\CalendarImport;
use App\Service\Covoiturage\RideService;
use App\Service\Notification\NotificationService;
use App\Service\Persistence\OrmStore;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

trait RideReservationsTrait
{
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

    public function testStatisticsExcludeTheFirstOfTwoClockJumpsIn1940(): void
    {
        $driver = $this->teacher();
        $id = $this->rides->propose($driver, $this->date, 'aller', '08:30', 1);
        $this->rides->changeReservation($this->teacher(), $id, true);
        $this->database->update('trajet', ['date_locale' => '1940-02-25', 'heure_depart' => '02:30:00'], ['id' => $id]);
        $stats = new \App\Service\Covoiturage\RideStatistics($this->database);
        $report = $stats->report(
            new \DateTimeImmutable('1940-02-01'),
            new \DateTimeImmutable('1941-01-01'),
            $driver,
            true,
        );
        self::assertSame(0, $report['personalYear']['rides']);
        self::assertSame([], $report['history']);
    }

    public function testStatisticsUseRealArrivalTimesAndWeightMonthlyTotals(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $pair = $this->rides->proposeRoundTrip($driver, $this->date, '08:00', '08:34', 2);
        foreach ($pair as $id) {
            $this->rides->changeReservation($passenger, $id, true);
        }
        $this->rides->changeReservation($this->teacher(), $pair['aller'], true);
        $this->database->update(
            'trajet',
            ['date_locale' => '2020-03-29', 'heure_depart' => '01:50:00'],
            ['id' => $pair['aller']],
        );
        $this->database->update(
            'trajet',
            ['date_locale' => '2020-03-29', 'heure_depart' => '02:30:00'],
            ['id' => $pair['retour']],
        );
        $stats = new \App\Service\Covoiturage\RideStatistics($this->database);
        $empty = $stats->report(
            new \DateTimeImmutable('2019-01-01'),
            new \DateTimeImmutable('2021-01-01'),
            $driver,
            true,
        );
        self::assertSame(array_fill(0, 12, 0), $empty['personalSeries']);
        self::assertSame([], $empty['history']);
        self::assertNull($empty['personalYear']['averageOccupants']);
        $march = new \DateTimeImmutable('2020-03-01');
        $report = fn(string $now) => $stats->report($march, new \DateTimeImmutable($now), $driver, true);
        self::assertSame(0, $report('2020-03-29T03:24:59+02:00')['personalYear']['rides']);
        self::assertSame(1, $report('2020-03-29T03:25:00+02:00')['personalYear']['rides']);
        self::assertSame(1, $report('2020-04-01T00:00:00+02:00')['personalYear']['rides']);
        $this->database->update('trajet', ['date_locale' => '2020-10-25'], ['id' => $pair['retour']]);
        self::assertSame(1, $report('2020-10-25T02:10:00+01:00')['personalYear']['rides']);
        self::assertSame(1, $report('2020-10-25T03:04:59+01:00')['personalYear']['rides']);
        $result = $report('2020-10-25T03:05:00+01:00');
        self::assertSame(2.5, $result['personalYear']['averageOccupants']);
        self::assertSame(2, $result['personalYear']['days']);
        self::assertSame([$pair['aller']], array_keys($result['history']));
        self::assertSame([0, 0, 1, 0, 0, 0, 0, 0, 0, 1, 0, 0], $result['personalSeries']);
        $this->database->update(
            'trajet',
            ['date_locale' => '2020-03-29', 'heure_depart' => '00:00:00'],
            ['id' => $pair['retour']],
        );
        $global = $stats->report($march, new \DateTimeImmutable('2021-01-01'), $driver, false);
        self::assertSame(1, $global['personalYear']['days']);
        self::assertSame(2, $global['personalMonth']['rides']);
        self::assertSame([], $global['history']);
    }

    public function testGlobalStatisticsTransferOnlyOneRowPerPopulatedMonth(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $stats = new \App\Service\Covoiturage\RideStatistics($this->database);
        $month = new \DateTimeImmutable('2018-06-01');
        // MariaDB compte les lignes envoyées sur cette connexion, hors SHOW STATUS.
        $sent = fn() => (int) $this->database->fetchAssociative("SHOW SESSION STATUS LIKE 'Rows_sent'")['Value'];
        for ($day = 1; $day <= 20; ++$day) {
            $this->database->insert('trajet', [
                'conducteur_id' => $driver,
                'date_locale' => sprintf('2018-06-%02d', $day),
                'sens' => 'aller',
                'heure_depart' => '08:00:00',
                'capacite' => 1,
                'statut' => 'ouvert',
            ]);
            $this->database->insert('reservation', [
                'trajet_id' => $this->database->lastInsertId(),
                'passager_id' => $passenger,
                'statut' => 'active',
                'reserve_le' => '2018-05-01 10:00:00',
            ]);
            if ($day === 1 || $day === 20) {
                $before = $sent();
                $report = $stats->report($month, new \DateTimeImmutable('2019-01-01'), $driver, false);
                self::assertSame(1, $sent() - $before);
                self::assertSame($day, $report['generalYear']['rides']);
            }
        }
    }

    public function testStatisticsFallBackToCurrentMonthOnNullByte(): void
    {
        $now = new \DateTimeImmutable('2026-03-31 22:30:00 UTC');
        $browser = $this->rideBrowser($this->teacher(), $now);

        foreach (['moi' => 'Moi', 'globale' => 'Globale'] as $scope => $label) {
            $page = $browser->request('GET', '/statistiques?mois=2020-05%00&vue=' . $scope);
            self::assertSame(200, $browser->getResponse()->getStatusCode());
            self::assertSame('Avril 2026', $page->filter('#statistics-period-title')->text());
            self::assertSame($label, $page->filter('.statistics-tabs a[aria-current]')->text());
            if ($scope === 'globale') {
                self::assertCount(0, $page->filter('.statistics-history'));
            }
        }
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

        $this->database->update('utilisateur', ['nom' => 'AutreEquipage'], ['id' => $other]);
        $third = $this->rides->propose($other, $this->date, 'aller', '08:00', 2);
        $this->rides->changeReservation($this->teacher(), $third, true);
        $this->rides->changeReservation($this->teacher(), $third, true);
        $this->database->update('trajet', ['date_locale' => '2020-05-13'], ['id' => $third]);
        $this->database->update('trajet', ['date_locale' => '2020-05-12'], ['id' => $mine]);
        $this->database->update('trajet', ['date_locale' => '2020-04-01'], ['id' => $external]);
        $this->database->update('trajet', ['date_locale' => '2020-05-12'], ['id' => $solo]);

        $stats = new \App\Service\Covoiturage\RideStatistics($this->database);
        $report = $stats->report(
            new \DateTimeImmutable('2020-05-01'),
            new \DateTimeImmutable('2021-01-01'),
            $passenger,
            true,
        );
        self::assertSame(7 / 3, $report['generalYear']['averageOccupants']);
        self::assertSame([$mine], array_keys($report['history']));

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
        self::assertStringNotContainsString('AutreEquipage', $page->text());
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        $global = $browser->request('GET', '/statistiques?mois=2020-05&vue=globale');
        self::assertSame('Globale', $global->filter('.statistics-tabs a[aria-current]')->text());
        self::assertSame(
            ['2', '3'],
            $global->filter('.statistics-metric')->first()->filter('dd')->each(static fn($cell) => $cell->text()),
        );
        self::assertCount(0, $global->filter('.statistics-history'));
        self::assertStringNotContainsString('CompagnonVisible', $global->text());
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

        self::assertCount(0, $page->selectButton('Nettoyer l’historique'));

        $now = new \DateTimeImmutable('2026-10-25T01:15:00Z');
        self::assertFalse($rides->offers($this->date, $passenger)[0]['upcoming']);
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertStringContainsString('Trajet terminé', $page->filter('#rides')->text());
        $page = $browser->request('GET', '/trajets');
        self::assertCount(0, $page->selectButton('Confirmer mon départ'));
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
}

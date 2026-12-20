<?php

namespace App\Tests\Functional\Covoiturage;

use App\Service\Covoiturage\RideCalendar;
use App\Service\Covoiturage\RideService;
use App\Service\Notification\NotificationService;
use App\Service\Persistence\OrmStore;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

trait RideCalendarTrait
{
    public function testHistoryPagesKeepUpcomingRidesAndInvitations(): void
    {
        $viewer = $this->teacher();
        $this->rides->propose($viewer, $this->date, 'aller', '07:15', 2);
        $this->rides->propose($this->teacher(), $this->date, 'retour', '17:00', 2, [$viewer]);
        $ids = [];
        for ($i = 0; $i < 51; ++$i) {
            $this->database->executeStatement(
                "INSERT INTO trajet (conducteur_id, date_locale, sens, heure_depart, capacite, statut)
                 VALUES (?, '2025-01-01', 'aller', '07:00', 2, 'annule')",
                [$viewer],
            );
            $ids[] = (int) $this->database->lastInsertId();
        }
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($viewer));
        foreach ([1 => 50, 2 => 1, 999 => 50, 'bad' => 50] as $number => $size) {
            $page = $browser->request('GET', '/trajets?page=' . $number);
            self::assertCount($size, $page->filter('[aria-labelledby="history-title"] article'));
            self::assertCount(1, $page->filter('#invitations article'));
            self::assertCount(1, $page->filter('[aria-labelledby="active-trips-title"] article'));
            self::assertCount(1, $page->selectButton('Nettoyer l’historique'));
            self::assertCount(1, $page->selectLink($number === 2 ? 'Page précédente' : 'Page suivante'));
            $data = $this->rides->personalPage($viewer, '', $number);
            self::assertSame(array_slice($ids, $number === 2 ? 50 : 0, $size), array_column($data['history'], 'id'));
        }
        $browser->submit($page->selectButton('Nettoyer l’historique')->form());
        $page = $browser->followRedirect();
        self::assertCount(0, $page->filter('[aria-labelledby="history-title"] article'));
        self::assertCount(1, $page->filter('#invitations article'));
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
}

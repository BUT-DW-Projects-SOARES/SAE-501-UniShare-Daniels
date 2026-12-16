<?php

namespace App\Tests\Functional\Covoiturage;

use App\Service\Covoiturage\RideCalendar;
use App\Service\Covoiturage\RideRules;
use App\Service\Covoiturage\RideService;
use App\Service\Notification\NotificationService;
use App\Service\Persistence\OrmStore;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

trait RideDatesTrait
{
    private function rideBrowser(int $viewer, DateTimeImmutable &$now): KernelBrowser
    {
        $services = $this->kernel->getContainer()->get('test.service_container');
        $this->rides = new RideService(
            $services->get(OrmStore::class),
            $services->get(NotificationService::class),
            static function () use (&$now): DateTimeImmutable {
                return $now;
            },
        );
        $services->set(RideService::class, $this->rides);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($viewer));
        return $browser;
    }

    public static function proposalHours(): iterable
    {
        yield ['2027-01-03 20:00', '07:15', '17:15'];
        yield ['2027-01-04 15:00', '15:05', '17:15'];
        yield ['2027-01-04 17:10', '17:15', '17:20'];
        yield ['2027-01-04 17:14', '17:19', '17:24'];
        yield ['2027-01-04 23:54', '23:58', '23:59'];
        yield ['2027-01-04 23:57:59', '23:58', '23:59'];
        yield ['2027-01-04 23:58', '23:59', null];
        yield ['2027-01-04 23:59', null, null];
    }

    #[DataProvider('proposalHours')]
    public function testCalendarSuggestionsCanBePublished(string $instant, ?string $out, ?string $back): void
    {
        $this->date = '2027-01-04';
        $now = new DateTimeImmutable($instant, new DateTimeZone('Europe/Paris'));
        $driver = $this->teacher();
        $browser = $this->rideBrowser($driver, $now);
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertCount((int) ($back !== null), $page->filter('#dialog option[value="aller_retour"]'));
        if ($out === null) {
            self::assertCount(0, $page->filter('[data-propose]'));
            return;
        }
        $form = $page->selectButton('Enregistrer le covoiturage')->form(['role' => 'driver']);
        self::assertSame($out, $form['departure']->getValue());
        if ($back !== null) {
            self::assertSame($back, $form['return_time']->getValue());
        }
        $browser->submit($form);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame(
            $back === null ? [$out . ':00'] : [$out . ':00', $back . ':00'],
            $this->database->fetchFirstColumn(
                'SELECT heure_depart FROM trajet WHERE conducteur_id = ? AND date_locale = ? ORDER BY sens',
                [$driver, $this->date],
            ),
        );
    }

    public function testCalendarFallsBackOnNullBytes(): void
    {
        $now = new DateTimeImmutable('2027-01-04 12:00', new DateTimeZone('Europe/Paris'));
        $browser = $this->rideBrowser($this->teacher(), $now);
        foreach (
            [
                'date=2027-01-05%00',
                'date=2027-01-04&du=2027-01-06%00&au=2027-01-07',
                'date=2027-01-04&du=2027-01-06&au=2027-01-07%00',
            ]
            as $query
        ) {
            $page = $browser->request('GET', '/calendrier?vue=personnalise&' . $query);
            self::assertCount(7, $page->filter('.calendar-week-days button'));
            self::assertSame('2027-01-04', $page->filter('.calendar-week-days [aria-pressed="true"]')->attr('value'));
        }
    }

    private function assertRideError(KernelBrowser $browser, string $message): void
    {
        $flashes = $browser->getRequest()->getSession()->getFlashBag();
        self::assertSame([$message], $flashes->peek('ride_error'));
        self::assertSame([], $flashes->peek('ride_success'));
        self::assertSame($message, $browser->followRedirect()->filter('.toast-error .toast-message')->text());
    }

    public function testInvalidProposalsAndEditsLeaveNoChanges(): void
    {
        $driver = $this->teacher();
        $other = $this->teacher();
        $now = new DateTimeImmutable($this->date . ' 06:00', new DateTimeZone('Europe/Paris'));
        $browser = $this->rideBrowser($driver, $now);
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        $values = $page
            ->selectButton('Enregistrer le covoiturage')
            ->form(['role' => 'driver'])
            ->getPhpValues();
        $count = fn() => $this->database->fetchOne('SELECT COUNT(*) FROM notification');
        $before = $count();
        $futureError = 'Choisissez une date et une heure de départ à venir.';
        foreach (['driver', 'passenger'] as $role) {
            foreach (
                ['date' => $this->date . "\0", 'departure' => "07:1\0", 'return_time' => "17:1\0"]
                as $field => $bad
            ) {
                $browser->request('POST', '/trajets/proposer', [
                    ...$values,
                    'role' => $role,
                    'driver_id' => $other,
                    $field => $bad,
                ]);
                self::assertSame(303, $browser->getResponse()->getStatusCode());
                self::assertSame(
                    '/calendrier' . ($field === 'date' ? '' : '?date=' . $this->date),
                    $browser->getResponse()->headers->get('Location'),
                );
                $this->assertRideError($browser, $futureError);
            }
        }
        $now = $now->setTime(7, 16);
        $browser->request('POST', '/trajets/proposer', $values);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        $this->assertRideError($browser, $futureError);
        self::assertSame(
            0,
            $this->database->fetchOne('SELECT COUNT(*) FROM trajet WHERE conducteur_id IN (?,?)', [$driver, $other]),
        );
        self::assertSame($before, $count());

        $id = $this->rides->propose($driver, $this->date, 'aller', '08:00', 2);
        $this->rides->changeReservation($other, $id, true);
        $before = $count();
        $page = $browser->request('GET', '/trajets');
        $edit = $page
            ->selectButton('Enregistrer le trajet')
            ->form(['departure' => '09:00', 'capacity' => '3'])
            ->getPhpValues();
        foreach (['date' => $this->date . "\0", 'departure' => "09:0\0"] as $field => $bad) {
            $browser->request('POST', '/trajets/' . $id . '/modifier', [...$edit, $field => $bad]);
            self::assertSame(303, $browser->getResponse()->getStatusCode());
            self::assertSame('/trajets', $browser->getResponse()->headers->get('Location'));
            $this->assertRideError(
                $browser,
                $field === 'date'
                    ? 'La date et l’heure de départ sont invalides.'
                    : 'Vérifiez la date, le sens, l’heure et le nombre de places (1 à 8).',
            );
        }
        self::assertSame(
            [$this->date, '08:00:00', 2],
            $this->database->fetchNumeric('SELECT date_locale, heure_depart, capacite FROM trajet WHERE id = ?', [$id]),
        );
        self::assertSame($before, $count());
    }

    public function testSpringClockChangeKeepsStrictLocalTimes(): void
    {
        $this->date = '2027-03-28';
        $now = new DateTimeImmutable($this->date . ' 15:00', new DateTimeZone('Europe/Paris'));
        $driver = $this->teacher();
        $this->rideBrowser($driver, $now);
        $calendar = (new RideCalendar($this->rides))->build($driver, $this->date, 'jour', '', '');
        self::assertNull($calendar['proposalMinimum']);
        self::assertSame('', $calendar['defaultDeparture']);
        self::assertNull(RideRules::departure($this->date, '02:30'));
        self::assertTrue($this->rides->isUpcoming($this->date, '15:00:01'));
        $now = $now->setTime(1, 0);
        $this->expectException(\DomainException::class);
        $this->rides->propose($driver, $this->date, 'aller', '02:30', 2);
    }
}

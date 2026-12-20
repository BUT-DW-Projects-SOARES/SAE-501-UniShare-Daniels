<?php

namespace App\Tests\Functional\Covoiturage;

use App\Service\Covoiturage\RideService;
use App\Service\Notification\NotificationService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

trait RideCreationTrait
{
    public function testOnlyActiveLegsConstrainDriverDepartureOrder(): void
    {
        $tomorrow = (new \DateTimeImmutable($this->date))->modify('+1 day')->format('Y-m-d');
        foreach (['aller' => 'retour', 'retour' => 'aller'] as $open => $cancelled) {
            $driver = $this->teacher();
            $pair = $this->rides->proposeRoundTrip($driver, $this->date, '08:00', '17:00', 2);
            $rows = fn() => $this->database->fetchAllAssociative(
                'SELECT * FROM trajet WHERE conducteur_id = ? ORDER BY id',
                [$driver],
            );
            $times = $open === 'aller' ? ['17:00', '18:00'] : ['08:00', '07:00'];
            $reject = function (string $date, string $direction, string $time) use (
                $rows,
                $pair,
                $open,
                $driver,
            ): void {
                $before = $rows();
                try {
                    $this->rides->edit($pair[$open], $date, $direction, $time, 2, $driver);
                    self::fail('Modification incohérente acceptée.');
                } catch (\DomainException $error) {
                    self::assertStringContainsString('trajets liés', $error->getMessage());
                }
                self::assertSame($before, $rows());
            };
            foreach ($times as $time) {
                $reject($this->date, $open, $time);
            }
            $this->rides->cancel($driver, $pair[$cancelled]);
            $reject($tomorrow, $open, $times[1]);
            $reject($this->date, $cancelled, $times[1]);
            $expected = $rows();
            foreach ($times as $time) {
                self::assertTrue($this->rides->edit($pair[$open], $this->date, $open, $time, 2, $driver));
                $expected[array_search($open, array_column($expected, 'sens'), true)]['heure_depart'] = $time . ':00';
                self::assertSame($expected, $rows());
            }
        }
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
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($driver));
        $selector = '#ride-edit-' . $ids['retour'] . ' [data-associated-time]';
        self::assertCount(1, $browser->request('GET', '/trajets')->filter($selector));
        $this->rides->cancel($driver, $ids['aller']);
        self::assertCount(0, $browser->request('GET', '/trajets')->filter($selector));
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
}

<?php

namespace App\Tests\Functional\Admin;

use App\Service\Admin\AdminOperationException;
use App\Service\Covoiturage\RideService;
use App\Service\Notification\NotificationService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AdminDataFixturesTrait.php';
require_once __DIR__ . '/AdminCancellationTrait.php';

final class AdminDataTest extends TestCase
{
    use AdminDataFixturesTrait;
    use AdminCancellationTrait;

    public function testAnonymizationClearsOnlyNotificationsAttributedToTheRemovedAccount(): void
    {
        $admin = $this->insertUser('ROLE_ADMIN', true);
        $actor = $this->insertUser('ROLE_ENSEIGNANT', true);
        $recipient = $this->insertUser('ROLE_ENSEIGNANT', true);
        $otherActor = $this->insertUser('ROLE_ENSEIGNANT', true);
        $notifications = $this->kernel->getContainer()->get('test.service_container')->get(NotificationService::class);
        $notifications->publish($recipient, 'reservation', 'Ancien Nom a rejoint le trajet aller.', $actor);
        $notifications->publish($recipient, 'reservation', 'Ancien Nom a rejoint le trajet retour.', $otherActor);
        $this->connection->update('utilisateur', ['prenom' => 'Nouveau', 'nom' => 'Nom'], ['id' => $actor]);
        $rides = $this->kernel->getContainer()->get('test.service_container')->get(RideService::class);
        $date = date('Y-m-d', strtotime('+2 days'));
        $id = $rides->propose($actor, $date, 'aller', '07:15', 2, note: 'À supprimer');
        $otherId = $rides->propose($otherActor, $date, 'aller', '07:15', 2, note: 'À garder');
        $this->admin->changeUser($admin, $actor, 'anonymiser');
        self::assertSame(
            [null, null],
            $this->connection->fetchNumeric('SELECT note, auteur_note_id FROM trajet WHERE id = ?', [$id]),
        );
        self::assertSame('À garder', $this->connection->fetchOne('SELECT note FROM trajet WHERE id = ?', [$otherId]));
        $rows = $this->connection->fetchAllAssociative(
            'SELECT contenu, acteur_id FROM notification WHERE utilisateur_id = ? ORDER BY id',
            [$recipient],
        );
        self::assertSame('Un enseignant a rejoint votre covoiturage.', $rows[0]['contenu']);
        self::assertNull($rows[0]['acteur_id']);
        self::assertSame('Ancien Nom a rejoint le trajet retour.', $rows[1]['contenu']);
        self::assertSame($otherActor, (int) $rows[1]['acteur_id']);
    }

    public function testApprovalSuspensionReactivationAndRolesArePersisted(): void
    {
        $adminId = $this->insertUser('ROLE_ADMIN', true);
        $teacherId = $this->insertUser('ROLE_ENSEIGNANT', false);
        self::assertNull($this->account($teacherId)['approuve_le']);
        self::assertTrue($this->admin->changeUser($adminId, $teacherId, 'approuver'));
        self::assertNotNull($this->account($teacherId)['approuve_le']);

        self::assertTrue($this->admin->changeUser($adminId, $teacherId, 'promouvoir'));
        self::assertSame('ROLE_ADMIN', $this->account($teacherId)['role']);
        self::assertTrue($this->admin->changeUser($adminId, $teacherId, 'retrograder'));
        self::assertSame('ROLE_ENSEIGNANT', $this->account($teacherId)['role']);

        self::assertTrue($this->admin->changeUser($adminId, $teacherId, 'suspendre'));
        self::assertNotNull($this->account($teacherId)['suspendu_le']);
        self::assertTrue($this->admin->changeUser($adminId, $teacherId, 'reactiver'));
        self::assertNull($this->account($teacherId)['suspendu_le']);
    }

    public function testAdministratorCannotSuspendTheirOwnAccount(): void
    {
        $adminId = $this->insertUser('ROLE_ADMIN', true);

        $this->expectException(AdminOperationException::class);
        $this->admin->changeUser($adminId, $adminId, 'suspendre');
    }

    public function testApprovalRequiresVerifiedEmail(): void
    {
        $adminId = $this->insertUser('ROLE_ADMIN', true);
        $teacherId = $this->insertUser('ROLE_ENSEIGNANT', false);
        $this->connection->update('utilisateur', ['email_verifie_le' => null], ['id' => $teacherId]);

        $this->expectException(AdminOperationException::class);
        $this->admin->changeUser($adminId, $teacherId, 'approuver');
    }

    public function testCancellationUpdatesTripAndBookingsAndNotifiesEachParticipantOnce(): void
    {
        $driver = $this->insertUser('ROLE_ENSEIGNANT', true);
        $passenger = $this->insertUser('ROLE_ENSEIGNANT', true);
        $this->connection->insert('trajet', [
            'conducteur_id' => $driver,
            'date_locale' => '2026-11-19',
            'sens' => 'aller',
            'heure_depart' => '07:15:00',
            'capacite' => 2,
            'statut' => 'ouvert',
        ]);
        $tripId = (int) $this->connection->lastInsertId();
        $this->connection->insert('reservation', [
            'trajet_id' => $tripId,
            'passager_id' => $passenger,
            'statut' => 'active',
            'reserve_le' => '2026-11-17 12:00:00',
        ]);

        self::assertTrue($this->admin->cancelTrip($tripId));
        self::assertFalse($this->admin->cancelTrip($tripId));
        self::assertSame('annule', $this->connection->fetchOne('SELECT statut FROM trajet WHERE id = ?', [$tripId]));
        $reservation = $this->connection->fetchAssociative(
            'SELECT statut, annule_le FROM reservation WHERE trajet_id = ?',
            [$tripId],
        );
        self::assertSame('annulee', $reservation['statut']);
        self::assertNotNull($reservation['annule_le']);

        $events = $this->connection->fetchFirstColumn(
            "SELECT utilisateur_id FROM notification WHERE type = 'trajet_annule' AND utilisateur_id IN (?, ?) ORDER BY id",
            [$driver, $passenger],
        );
        self::assertSame([$driver, $passenger], array_map('intval', $events));
    }

    public function testAnonymizationPreservesTripsAndCannotBeReactivated(): void
    {
        $adminId = $this->insertUser('ROLE_ADMIN', true);
        $teacherId = $this->insertUser('ROLE_ENSEIGNANT', true);
        $this->connection->insert('trajet', [
            'conducteur_id' => $teacherId,
            'date_locale' => '2026-11-19',
            'sens' => 'aller',
            'heure_depart' => '07:30:00',
            'capacite' => 2,
            'statut' => 'ouvert',
        ]);
        $tripId = (int) $this->connection->lastInsertId();

        self::assertTrue($this->admin->changeUser($adminId, $teacherId, 'anonymiser'));
        $user = $this->connection->fetchAssociative('SELECT * FROM utilisateur WHERE id = ?', [$teacherId]);
        self::assertSame('Utilisateur', $user['prenom']);
        self::assertSame('Supprimé', $user['nom']);
        self::assertNotNull($user['anonymise_le']);
        self::assertNotNull($user['suspendu_le']);
        self::assertNull($user['ade_identifiant']);
        self::assertSame(
            $teacherId,
            (int) $this->connection->fetchOne('SELECT conducteur_id FROM trajet WHERE id = ?', [$tripId]),
        );

        $this->expectException(AdminOperationException::class);
        $this->admin->changeUser($adminId, $teacherId, 'reactiver');
    }

    public function testTripEditAndDeletionFollowTheCancellationState(): void
    {
        $driver = $this->insertUser('ROLE_ENSEIGNANT', true);
        $original = $this->date('+2 days');
        $destination = $this->date('+3 days');
        $this->addPresence($driver, $destination);
        $this->connection->insert('trajet', [
            'conducteur_id' => $driver,
            'date_locale' => $original,
            'sens' => 'aller',
            'heure_depart' => '07:30:00',
            'capacite' => 2,
            'statut' => 'ouvert',
        ]);
        $trip = (int) $this->connection->lastInsertId();
        $this->admin->editTrip($trip, $destination, 'retour', '17:15', 3);
        self::assertSame($destination, $this->admin->crew($trip)['trip']['date_locale']);
        self::assertSame('retour', $this->admin->crew($trip)['trip']['sens']);
        try {
            $this->admin->deleteTrip($trip);
            self::fail('An open trip cannot be deleted.');
        } catch (AdminOperationException) {
            self::assertNotNull($this->admin->crew($trip));
        }

        $this->admin->cancelTrip($trip);
        $this->admin->deleteTrip($trip);
        self::assertNull($this->admin->crew($trip));
    }

    public function testTripEditRejectsDriverConflictWithoutMutatingTrip(): void
    {
        $driver = $this->insertUser('ROLE_ENSEIGNANT', true);
        $first = $this->insertTrip($driver, $this->date('+2 days'));
        $destination = $this->date('+3 days');
        $this->insertTrip($driver, $destination);
        $this->addPresence($driver, $destination);
        $this->assertRejectedEdit($first, $destination, '08:00', 'déjà un covoiturage');
    }

    public function testTripEditRejectsRetainedPassengerConflict(): void
    {
        $driver = $this->insertUser('ROLE_ENSEIGNANT', true);
        $otherDriver = $this->insertUser('ROLE_ENSEIGNANT', true);
        $passenger = $this->insertUser('ROLE_ENSEIGNANT', true);
        $destination = $this->date('+3 days');
        $first = $this->insertTrip($driver, $this->date('+2 days'));
        $other = $this->insertTrip($otherDriver, $destination);
        $this->insertBooking($first, $passenger);
        $this->insertBooking($other, $passenger);
        $this->addPresence($driver, $destination);
        $this->addPresence($passenger, $destination);
        $this->assertRejectedEdit($first, $destination, '08:00', 'déjà un covoiturage');
    }

    public function testReschedulingRejectsPastDepartureAndPreservesBookingsWithoutAde(): void
    {
        $driver = $this->insertUser('ROLE_ENSEIGNANT', true);
        $passenger = $this->insertUser('ROLE_ENSEIGNANT', true);
        $canceledPassenger = $this->insertUser('ROLE_ENSEIGNANT', true);
        $trip = $this->insertTrip($driver, $this->date('+5 days'));
        $this->insertBooking($trip, $passenger);
        $this->insertBooking($trip, $canceledPassenger);
        $this->connection->update(
            'reservation',
            ['statut' => 'annulee', 'annule_le' => gmdate('Y-m-d H:i:s')],
            ['trajet_id' => $trip, 'passager_id' => $canceledPassenger],
        );
        $past = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris')))->modify('-1 minute');
        $this->assertRejectedEdit($trip, $past->format('Y-m-d'), $past->format('H:i'), 'départ à venir');
        $destination = $this->date('+6 days');
        $this->admin->editTrip($trip, $destination, 'aller', '08:00', 3);
        self::assertSame($destination, $this->admin->crew($trip)['trip']['date_locale']);
        self::assertSame('active', $this->booking($trip, $passenger)['statut']);
        self::assertSame('annulee', $this->booking($trip, $canceledPassenger)['statut']);
        self::assertSame(
            2,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM notification WHERE type = 'trajet_modifie' AND utilisateur_id IN (?, ?)",
                [$driver, $passenger],
            ),
        );
        self::assertSame(
            0,
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM notification WHERE utilisateur_id = ?', [
                $canceledPassenger,
            ]),
        );
    }

    public function testSameDateEditingDoesNotRequireNewAdePresence(): void
    {
        $driver = $this->insertUser('ROLE_ENSEIGNANT', true);
        $passenger = $this->insertUser('ROLE_ENSEIGNANT', true);
        $date = $this->date('+5 days');
        $trip = $this->insertTrip($driver, $date);
        $this->insertBooking($trip, $passenger);
        $this->admin->editTrip($trip, $date, 'aller', '09:00', 2);
        self::assertSame('09:00:00', $this->admin->crew($trip)['trip']['heure_depart']);
        self::assertSame('active', $this->booking($trip, $passenger)['statut']);
    }

    public function testDashboardCountsCombinedParisDepartureAtItsBoundary(): void
    {
        $service = $this->kernel
            ->getContainer()
            ->get('test.service_container')
            ->get(\App\Service\Admin\AdminDashboardService::class);
        $now = new \DateTimeImmutable('2031-06-14T21:00:00Z');
        $baselines = [];
        foreach ([0, 1, 2] as $seconds) {
            $baselines[$seconds] = (int) $service->dashboard($now->modify('+' . $seconds . ' seconds'))[
                'trajets_a_venir'
            ];
        }
        $driver = $this->insertUser('ROLE_ENSEIGNANT', true);
        foreach (
            [
                ['2031-06-13', '23:59:59', 'ouvert'],
                ['2031-06-14', '22:59:59', 'ouvert'],
                ['2031-06-14', '23:00:00', 'ouvert'],
                ['2031-06-14', '23:00:01', 'ouvert'],
                ['2031-06-15', '00:00:00', 'ouvert'],
                ['2031-06-15', '00:00:00', 'annule'],
            ]
            as [$date, $time, $status]
        ) {
            $this->connection->insert('trajet', [
                'conducteur_id' => $driver,
                'date_locale' => $date,
                'heure_depart' => $time,
                'sens' => 'aller',
                'capacite' => 3,
                'statut' => $status,
            ]);
        }
        foreach ([0 => 3, 1 => 2, 2 => 1] as $seconds => $expected) {
            self::assertSame(
                $baselines[$seconds] + $expected,
                (int) $service->dashboard($now->modify('+' . $seconds . ' seconds'))['trajets_a_venir'],
            );
        }
    }

    private function assertRejectedEdit(int $id, string $date, string $time, string $message): void
    {
        $trip = $this->connection->fetchAssociative('SELECT * FROM trajet WHERE id = ?', [$id]);
        $bookings = $this->connection->fetchAllAssociative(
            'SELECT * FROM reservation WHERE trajet_id = ? ORDER BY id',
            [$id],
        );
        $notifications = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM notification');
        try {
            $this->admin->editTrip($id, $date, 'aller', $time, 3);
            self::fail('Invalid administrative edit must fail.');
        } catch (AdminOperationException $error) {
            self::assertStringContainsString($message, $error->getMessage());
            self::assertSame($trip, $this->connection->fetchAssociative('SELECT * FROM trajet WHERE id = ?', [$id]));
            self::assertSame(
                $bookings,
                $this->connection->fetchAllAssociative('SELECT * FROM reservation WHERE trajet_id = ? ORDER BY id', [
                    $id,
                ]),
            );
            self::assertSame($notifications, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM notification'));
        }
    }
}

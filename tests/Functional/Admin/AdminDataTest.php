<?php

namespace App\Tests\Functional\Admin;

use App\Kernel;
use App\Service\Admin\AdminData;
use App\Service\Admin\AdminOperationException;
use App\Service\Notification\NotificationService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class AdminDataTest extends TestCase
{
    private Kernel $kernel;
    private Connection $connection;
    private AdminData $admin;

    public function testAnonymizationClearsOnlyNotificationsAttributedToTheRemovedAccount(): void
    {
        $admin = $this->insertUser('ROLE_ADMIN', true);
        $actor = $this->insertUser('ROLE_ENSEIGNANT', true);
        $recipient = $this->insertUser('ROLE_ENSEIGNANT', true);
        $otherActor = $this->insertUser('ROLE_ENSEIGNANT', true);
        $notifications = new NotificationService(
            new \App\Service\Persistence\OrmStore($this->kernel->getContainer()->get('doctrine')),
        );
        $notifications->publish($recipient, 'reservation', 'Ancien Nom a rejoint le trajet aller.', $actor);
        $notifications->publish($recipient, 'reservation', 'Ancien Nom a rejoint le trajet retour.', $otherActor);
        $this->connection->update('utilisateur', ['prenom' => 'Nouveau', 'nom' => 'Nom'], ['id' => $actor]);
        $this->admin->changeUser($admin, $actor, 'anonymiser');
        $rows = $this->connection->fetchAllAssociative(
            'SELECT contenu, acteur_id FROM notification WHERE utilisateur_id = ? ORDER BY id',
            [$recipient],
        );
        self::assertSame('Un enseignant a rejoint votre covoiturage.', $rows[0]['contenu']);
        self::assertNull($rows[0]['acteur_id']);
        self::assertSame('Ancien Nom a rejoint le trajet retour.', $rows[1]['contenu']);
        self::assertSame($otherActor, (int) $rows[1]['acteur_id']);
    }

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $this->connection = $this->kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $this->connection->fetchOne('SELECT DATABASE()'));
        $this->connection->beginTransaction();
        $this->admin = $this->kernel->getContainer()->get('test.service_container')->get(AdminData::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->kernel->shutdown();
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

    public function testProjectIdCanBeSavedChangedAndCleared(): void
    {
        $this->admin->changeProjectId('24');
        self::assertSame('24', $this->admin->projectId());
        $this->admin->changeProjectId('25');
        self::assertSame('25', $this->admin->projectId());
        $this->admin->changeProjectId('');
        self::assertSame('', $this->admin->projectId());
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
        $this->connection->insert('trajet', [
            'conducteur_id' => $driver,
            'date_locale' => '2026-11-19',
            'sens' => 'aller',
            'heure_depart' => '07:30:00',
            'capacite' => 2,
            'statut' => 'ouvert',
        ]);
        $trip = (int) $this->connection->lastInsertId();
        $this->admin->editTrip($trip, '2026-11-20', 'retour', '17:15', 3);
        self::assertSame('2026-11-20', $this->admin->crew($trip)['trip']['date_locale']);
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

    public function testAnonymizationCancelsFutureActivitiesAndPreservesHistory(): void
    {
        $admin = $this->insertUser('ROLE_ADMIN', true);
        $target = $this->insertUser('ROLE_ENSEIGNANT', true);
        $driver = $this->insertUser('ROLE_ENSEIGNANT', true);
        $passenger = $this->insertUser('ROLE_ENSEIGNANT', true);
        $future = (new \DateTimeImmutable('tomorrow'))->format('Y-m-d');
        $past = (new \DateTimeImmutable('yesterday'))->format('Y-m-d');

        $driven = $this->insertTrip($target, $future);
        $other = $this->insertTrip($driver, $future);
        $history = $this->insertTrip($target, $past);
        $this->insertBooking($driven, $passenger);
        $this->insertBooking($other, $target);
        $this->insertBooking($history, $passenger);

        self::assertTrue($this->admin->changeUser($admin, $target, 'anonymiser'));
        self::assertSame('annule', $this->admin->crew($driven)['trip']['statut']);
        self::assertSame(
            'annulee',
            $this->connection->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ? AND passager_id = ?', [
                $driven,
                $passenger,
            ]),
        );
        self::assertSame('ouvert', $this->admin->crew($other)['trip']['statut']);
        self::assertSame(
            'annulee',
            $this->connection->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ? AND passager_id = ?', [
                $other,
                $target,
            ]),
        );
        self::assertSame(
            0,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM reservation WHERE trajet_id = ? AND statut = 'active'",
                [$other],
            ),
        );
        self::assertSame('ouvert', $this->admin->crew($history)['trip']['statut']);
        self::assertSame(
            'active',
            $this->connection->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ? AND passager_id = ?', [
                $history,
                $passenger,
            ]),
        );
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM notification WHERE utilisateur_id = ? AND type = 'trajet_annule'",
                [$passenger],
            ),
        );
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM notification WHERE utilisateur_id = ? AND type = 'reservation_annulee'",
                [$driver],
            ),
        );
    }

    public function testTripEditRejectsDriverConflictWithoutMutatingTrip(): void
    {
        $driver = $this->insertUser('ROLE_ENSEIGNANT', true);
        $first = $this->insertTrip($driver, '2027-01-05');
        $this->insertTrip($driver, '2027-01-06');

        try {
            $this->admin->editTrip($first, '2027-01-06', 'aller', '08:00', 3);
            self::fail('A driver cannot have two active trips in the same direction on the same day.');
        } catch (AdminOperationException) {
            self::assertSame('2027-01-05', $this->admin->crew($first)['trip']['date_locale']);
            self::assertSame(
                0,
                (int) $this->connection->fetchOne(
                    "SELECT COUNT(*) FROM notification WHERE utilisateur_id = ? AND type = 'trajet_modifie'",
                    [$driver],
                ),
            );
        }
    }

    public function testTripEditRejectsRetainedPassengerConflict(): void
    {
        $driver = $this->insertUser('ROLE_ENSEIGNANT', true);
        $otherDriver = $this->insertUser('ROLE_ENSEIGNANT', true);
        $passenger = $this->insertUser('ROLE_ENSEIGNANT', true);
        $first = $this->insertTrip($driver, '2027-01-05');
        $other = $this->insertTrip($otherDriver, '2027-01-06');
        $this->insertBooking($first, $passenger);
        $this->insertBooking($other, $passenger);

        $this->expectException(AdminOperationException::class);
        $this->admin->editTrip($first, '2027-01-06', 'aller', '08:00', 3);
    }

    private function insertTrip(int $driver, string $date): int
    {
        $this->connection->insert('trajet', [
            'conducteur_id' => $driver,
            'date_locale' => $date,
            'sens' => 'aller',
            'heure_depart' => '07:30:00',
            'capacite' => 3,
            'statut' => 'ouvert',
        ]);

        return (int) $this->connection->lastInsertId();
    }

    private function insertBooking(int $trip, int $passenger): void
    {
        $this->connection->insert('reservation', [
            'trajet_id' => $trip,
            'passager_id' => $passenger,
            'statut' => 'active',
            'reserve_le' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    private function insertUser(string $role, bool $active): int
    {
        $this->connection->insert('utilisateur', [
            'email' => bin2hex(random_bytes(8)) . '@example.invalid',
            'prenom' => 'Camille',
            'nom' => 'Test',
            'mot_de_passe_hash' => password_hash('test-fixture', PASSWORD_DEFAULT),
            'role' => $role,
            'email_verifie_le' => '2026-11-17 12:00:00',
            'approuve_le' => $active ? '2026-11-17 12:00:00' : null,
            'cree_le' => '2026-11-17 12:00:00',
        ]);

        return (int) $this->connection->lastInsertId();
    }

    private function account(int $id): array
    {
        return $this->connection->fetchAssociative(
            'SELECT role, approuve_le, suspendu_le FROM utilisateur WHERE id = ?',
            [$id],
        );
    }
}

<?php

namespace App\Tests\Functional\Admin;

use App\Kernel;
use App\Service\Admin\AdminData;
use App\Service\Admin\AdminOperationException;
use App\Service\Admin\AdminUserService;
use App\Service\Covoiturage\RideService;
use App\Service\Notification\NotificationService;
use App\Service\Persistence\OrmStore;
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
        $notifications = $this->kernel->getContainer()->get('test.service_container')->get(NotificationService::class);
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

    public function testSuspensionCancelsFutureDriverAndPassengerActivitiesOnlyOnce(): void
    {
        $admin = $this->insertUser('ROLE_ADMIN', true);
        $target = $this->insertUser('ROLE_ENSEIGNANT', true);
        $driver = $this->insertUser('ROLE_ENSEIGNANT', true);
        $passenger = $this->insertUser('ROLE_ENSEIGNANT', true);
        $driven = $this->insertTrip($target, $this->date('+2 days'));
        $joined = $this->insertTrip($driver, $this->date('+3 days'));
        $pastDriven = $this->insertTrip($target, $this->date('-2 days'));
        $pastJoined = $this->insertTrip($driver, $this->date('-3 days'));
        $this->insertBooking($driven, $passenger);
        $this->insertBooking($joined, $target);
        $this->insertBooking($joined, $passenger);
        $this->insertBooking($pastDriven, $passenger);
        $this->insertBooking($pastJoined, $target);

        self::assertTrue($this->admin->changeUser($admin, $target, 'suspendre'));
        self::assertSame('annule', $this->admin->crew($driven)['trip']['statut']);
        self::assertSame('annulee', $this->booking($driven, $passenger)['statut']);
        self::assertSame('ouvert', $this->admin->crew($joined)['trip']['statut']);
        self::assertSame('annulee', $this->booking($joined, $target)['statut']);
        self::assertSame('active', $this->booking($joined, $passenger)['statut']);
        self::assertSame(
            2,
            3 -
                (int) $this->connection->fetchOne(
                    "SELECT COUNT(*) FROM reservation WHERE trajet_id = ? AND statut = 'active'",
                    [$joined],
                ),
        );
        self::assertSame('ouvert', $this->admin->crew($pastDriven)['trip']['statut']);
        self::assertSame('active', $this->booking($pastDriven, $passenger)['statut']);
        self::assertSame('ouvert', $this->admin->crew($pastJoined)['trip']['statut']);
        self::assertSame('active', $this->booking($pastJoined, $target)['statut']);
        $notifications = $this->connection->fetchAllAssociative(
            'SELECT utilisateur_id, type, contenu FROM notification WHERE utilisateur_id IN (?, ?) ORDER BY id',
            [$driver, $passenger],
        );
        self::assertCount(2, $notifications);
        foreach ($notifications as $notification) {
            self::assertStringContainsString('suspension', $notification['contenu']);
        }
        self::assertFalse($this->admin->changeUser($admin, $target, 'suspendre'));
        self::assertSame(
            $notifications,
            $this->connection->fetchAllAssociative(
                'SELECT utilisateur_id, type, contenu FROM notification WHERE utilisateur_id IN (?, ?) ORDER BY id',
                [$driver, $passenger],
            ),
        );
        self::assertTrue($this->admin->changeUser($admin, $target, 'reactiver'));
        self::assertSame('annule', $this->admin->crew($driven)['trip']['statut']);
        self::assertSame('annulee', $this->booking($joined, $target)['statut']);
    }

    public function testSuspensionCancelsReservationsDepartingInTheSecondRepeatedHour(): void
    {
        $admin = $this->insertUser('ROLE_ADMIN', true);
        $teacher = $this->insertUser('ROLE_ENSEIGNANT', true);
        $driver = $this->insertUser('ROLE_ENSEIGNANT', true);
        $trip = $this->insertTrip($driver, '2026-10-25');
        $past = $this->insertTrip($driver, '2026-10-25');
        $this->connection->update('trajet', ['heure_depart' => '02:30:00'], ['id' => $trip]);
        $this->connection->update('trajet', ['heure_depart' => '01:30:00'], ['id' => $past]);
        $this->insertBooking($trip, $teacher);
        $this->insertBooking($past, $teacher);
        $services = $this->kernel->getContainer()->get('test.service_container');
        $orm = $services->get(OrmStore::class);
        $notifications = $services->get(NotificationService::class);
        $rides = new RideService($orm, $notifications, static fn() => new \DateTimeImmutable('2026-10-25T00:45:00Z'));
        $users = new AdminUserService($orm, $notifications, $rides);

        self::assertTrue($users->changeUser($admin, $teacher, 'suspendre'));
        self::assertSame('annulee', $this->booking($trip, $teacher)['statut']);
        self::assertSame('active', $this->booking($past, $teacher)['statut']);
        self::assertSame('ouvert', $this->admin->crew($trip)['trip']['statut']);
        self::assertSame(
            'reservation_annulee',
            $this->connection->fetchOne('SELECT type FROM notification WHERE utilisateur_id = ?', [$driver]),
        );
    }

    public function testReschedulingRejectsPastDepartureAndRequiresEveryActiveParticipantsAde(): void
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
        $this->assertRejectedEdit($trip, $destination, '08:00', 'Chaque participant');
        $this->addPresence($driver, $destination);
        $this->assertRejectedEdit($trip, $destination, '08:00', 'Chaque participant');
        $this->addPresence($passenger, $destination);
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

    public function testAccountCancellationQueuesEnabledChannelsAndKeepsRecipientPreferences(): void
    {
        foreach (['suspendre' => 'suspension', 'anonymiser' => 'suppression'] as $action => $reason) {
            foreach ([true, false] as $drives) {
                foreach ([[1, 1, 1], [0, 0, 0], [0, 1, 1], [1, 0, 0]] as [$site, $email, $push]) {
                    $actor = $this->insertUser('ROLE_ADMIN', true);
                    $target = $this->insertUser('ROLE_ENSEIGNANT', true);
                    $recipient = $this->insertUser('ROLE_ENSEIGNANT', true);
                    $preferences = [
                        'notifications_site' => $site,
                        'notifications_email' => $email,
                        'notifications_push' => $push,
                    ];
                    $this->connection->update('utilisateur', $preferences, ['id' => $recipient]);
                    $endpoint = 'https://fcm.googleapis.com/fcm/send/' . bin2hex(random_bytes(12));
                    $this->connection->insert('push_subscription', [
                        'utilisateur_id' => $recipient,
                        'endpoint' => $endpoint,
                        'endpoint_hash' => hash('sha256', $endpoint),
                        'p256dh' => 'fixture',
                        'auth' => 'fixture',
                        'cree_le' => gmdate('Y-m-d H:i:s'),
                    ]);
                    $date = $this->date('+2 days');
                    $trip = $this->insertTrip($drives ? $target : $recipient, $date);
                    $direction = $drives ? 'aller' : 'retour';
                    $this->connection->update(
                        'trajet',
                        ['sens' => $direction, 'heure_depart' => '17:45:00'],
                        ['id' => $trip],
                    );
                    $this->insertBooking($trip, $drives ? $recipient : $target);
                    self::assertTrue($this->admin->changeUser($actor, $target, $action));
                    $notification = $this->connection->fetchAssociative(
                        'SELECT id, contenu, masquee_le FROM notification WHERE utilisateur_id = ?',
                        [$recipient],
                    );
                    foreach (
                        [
                            $direction,
                            (new \DateTimeImmutable($date))->format('d/m/Y'),
                            '17:45',
                            $reason,
                            $drives ? 'annulé' : 'a quitté',
                        ]
                        as $detail
                    ) {
                        self::assertStringContainsString($detail, $notification['contenu']);
                    }
                    self::assertSame((bool) $site, $notification['masquee_le'] === null);
                    $mail = $this->connection->fetchAssociative(
                        'SELECT etat, tentatives FROM ride_mail_outbox WHERE notification_id = ?',
                        [$notification['id']],
                    );
                    self::assertSame($email ? ['etat' => 'en_attente', 'tentatives' => 0] : false, $mail);
                    self::assertSame(
                        $push,
                        (int) $this->connection->fetchOne(
                            'SELECT COUNT(*) FROM push_outbox WHERE notification_id = ?',
                            [$notification['id']],
                        ),
                    );
                    self::assertSame(
                        $preferences,
                        array_map(
                            'intval',
                            $this->connection->fetchAssociative(
                                'SELECT notifications_site, notifications_email, notifications_push FROM utilisateur WHERE id = ?',
                                [$recipient],
                            ),
                        ),
                    );
                }
            }
        }
    }

    public function testAccountSuspensionRetriesAndDeliversOnlyTheCommittedMail(): void
    {
        $actor = $this->insertUser('ROLE_ADMIN', true);
        $recipient = $this->insertUser('ROLE_ENSEIGNANT', true);
        $target = $this->insertUser('ROLE_ENSEIGNANT', true);
        $this->connection->update('utilisateur', ['notifications_email' => 1], ['id' => $recipient]);
        $trip = $this->insertTrip($recipient, $this->date('+2 days'));
        $this->insertBooking($trip, $target);
        $this->connection->commit();
        $trigger = 'retry_admin_' . bin2hex(random_bytes(6));
        $services = $this->kernel->getContainer()->get('test.service_container');
        $mail = $this->createMock(\Symfony\Component\Mailer\MailerInterface::class);
        $mail
            ->expects(self::once())
            ->method('send')
            ->willReturnCallback(function ($email) use ($recipient): void {
                self::assertFalse($this->connection->isTransactionActive());
                self::assertStringContainsString('suspension', $email->getTextBody());
                self::assertSame(
                    1,
                    (int) $this->connection->fetchOne('SELECT COUNT(*) FROM notification WHERE utilisateur_id = ?', [
                        $recipient,
                    ]),
                );
            });
        $mailer = new \App\Service\Notification\UniShareMailer(
            $mail,
            new \Psr\Log\NullLogger(),
            $services->get('router'),
            $services->get('twig'),
            'sender@example.invalid',
            'null://null',
            'https://example.invalid',
            'test',
        );
        $orm = $services->get(\App\Service\Persistence\OrmStore::class);
        $service = new AdminUserService(
            $orm,
            $services->get(NotificationService::class),
            $services->get(RideService::class),
        );
        $mailQueue = new \App\Service\Notification\RideMailQueue($orm, $mailer);
        try {
            $this->connection->executeStatement('SET @unishare_admin_retry = 0');
            $this->connection->executeStatement(
                "CREATE TRIGGER $trigger BEFORE UPDATE ON utilisateur FOR EACH ROW
                    BEGIN
                        IF OLD.id = $target AND OLD.suspendu_le IS NULL AND NEW.suspendu_le IS NOT NULL THEN
                            SET @unishare_admin_retry = @unishare_admin_retry + 1;
                            IF @unishare_admin_retry < 3 THEN
                                SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = 1205, MESSAGE_TEXT = 'Test lock timeout';
                            END IF;
                        END IF;
                    END",
            );
            self::assertTrue($service->changeUser($actor, $target, 'suspendre'));
            self::assertSame(3, (int) $this->connection->fetchOne('SELECT @unishare_admin_retry'));
            self::assertSame(
                'annulee',
                $this->connection->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ?', [$trip]),
            );
            $queued = $this->connection->fetchAllAssociative(
                'SELECT m.etat, m.tentatives FROM ride_mail_outbox m
                 JOIN notification n ON n.id = m.notification_id WHERE n.utilisateur_id = ?',
                [$recipient],
            );
            self::assertSame([['etat' => 'en_attente', 'tentatives' => 0]], $queued);
            self::assertSame(1, $mailQueue->run()['sent']);
            self::assertSame(0, $mailQueue->run()['sent']);
        } finally {
            $this->connection->executeStatement("DROP TRIGGER IF EXISTS $trigger");
            $this->connection->delete('reservation', ['trajet_id' => $trip]);
            $this->connection->delete('trajet', ['id' => $trip]);
            foreach ([$target, $recipient, $actor] as $id) {
                $this->connection->delete('utilisateur', ['id' => $id]);
            }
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

    private function date(string $relative): string
    {
        return (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Paris')))->modify($relative)->format('Y-m-d');
    }

    private function booking(int $trip, int $passenger): array
    {
        return $this->connection->fetchAssociative(
            'SELECT statut, annule_le FROM reservation WHERE trajet_id = ? AND passager_id = ?',
            [$trip, $passenger],
        );
    }

    private function addPresence(int $id, string $date): void
    {
        $this->connection->executeStatement(
            "INSERT INTO calendrier_ade (utilisateur_id, url_ical_chiffree, statut_sync) VALUES (?, '', 'en_attente') ON DUPLICATE KEY UPDATE utilisateur_id = utilisateur_id",
            [$id],
        );
        $calendar = $this->connection->fetchOne('SELECT id FROM calendrier_ade WHERE utilisateur_id = ?', [$id]);
        $this->connection->insert('creneau_cours', [
            'calendrier_id' => $calendar,
            'uid_ical' => bin2hex(random_bytes(16)),
            'identifiant_occurrence' => 'once',
            'date_locale' => $date,
            'debut_utc' => $date . ' 08:00:00',
            'fin_utc' => $date . ' 09:00:00',
        ]);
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

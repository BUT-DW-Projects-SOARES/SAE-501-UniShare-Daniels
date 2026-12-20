<?php

namespace App\Tests\Functional\Admin;

use App\Service\Admin\AdminUserService;
use App\Service\Covoiturage\RideService;
use App\Service\Notification\NotificationService;
use App\Service\Persistence\OrmStore;

trait AdminCancellationTrait
{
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
}

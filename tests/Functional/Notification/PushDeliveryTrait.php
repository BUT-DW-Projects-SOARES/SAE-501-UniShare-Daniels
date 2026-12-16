<?php

namespace App\Tests\Functional\Notification;

use App\Command\PushSendCommand;
use App\Service\Notification\NotificationService;
use App\Service\Notification\PushConfiguration;
use App\Service\Notification\PushService;
use App\Service\Notification\PushTransport;
use App\Service\Notification\PushWorker;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use LogicException;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

trait PushDeliveryTrait
{
    public function testAtomicPublicationRollbackAndBoundedRetriesWithoutNetwork(): void
    {
        self::createClient();
        $owner = $this->account();
        $push = self::getContainer()->get(PushService::class);
        $push->subscribe($owner->getId(), $this->subscription());
        $notifications = self::getContainer()->get(NotificationService::class);
        $this->db->beginTransaction();
        $notifications->publish($owner->getId(), 'reservation', 'Private business message');
        self::assertSame(1, $this->rowCount('push_outbox'));
        $this->db->rollBack();
        self::getContainer()->get(OrmStore::class)->manager()->clear();
        self::assertSame(0, $this->rowCount('push_outbox'));
        self::assertSame(0, $this->rowCount('notification'));
        $notifications->publish($owner->getId(), 'reservation', 'Private business message');
        $transport = $this->createMock(PushTransport::class);
        $transport->expects(self::exactly(5))->method('send')->willReturn(503);
        $worker = new PushWorker(self::getContainer()->get(OrmStore::class), $transport);
        for ($i = 0; $i < 5; $i++) {
            $this->db->executeStatement("UPDATE push_outbox SET disponible_le = '2020-01-01'");
            self::assertSame(1, $worker->run());
            if ($i < 4) {
                self::assertSame(0, $worker->run());
            }
        }
        self::assertSame(0, $this->rowCount('push_outbox'));
        self::assertSame(1, $this->rowCount('notification'));
        self::assertStringNotContainsString('Private', self::getContainer()->get(PushConfiguration::class)->payload());
    }

    public function testSuccessExpiredPermanentDisabledAndSuspendedDeliveries(): void
    {
        self::createClient();
        $owner = $this->account();
        $push = self::getContainer()->get(PushService::class);
        $orm = self::getContainer()->get(OrmStore::class);
        foreach ([201, 400, 404, 410] as $status) {
            $push->subscribe($owner->getId(), $this->subscription());
            self::getContainer()->get(NotificationService::class)->publish($owner->getId(), 'test', 'Private');
            $transport = $this->createMock(PushTransport::class);
            $transport->expects(self::once())->method('send')->willReturn($status);
            $worker = new PushWorker($orm, $transport);
            self::assertGreaterThanOrEqual(1, $worker->run());
            self::assertSame(
                [
                    'sent' => (int) ($status === 201),
                    'retried' => 0,
                    'rejected' => (int) ($status === 400),
                    'expired' => (int) in_array($status, [404, 410], true),
                ],
                $worker->statistics(),
            );
            self::assertSame(0, $this->rowCount('push_outbox'));
            if (in_array($status, [404, 410])) {
                self::assertSame(0, $this->rowCount('push_subscription'));
            }
            $push->disable($owner->getId());
        }
        foreach (
            ['notifications_push' => 0, 'suspendu_le' => gmdate('Y-m-d H:i:s'), 'anonymise_le' => gmdate('Y-m-d H:i:s')]
            as $field => $value
        ) {
            $this->db->update(
                'utilisateur',
                ['notifications_push' => 0, 'suspendu_le' => null, 'anonymise_le' => null],
                ['id' => $owner->getId()],
            );
            $push->subscribe($owner->getId(), $this->subscription());
            self::getContainer()->get(NotificationService::class)->publish($owner->getId(), 'test', 'Private');
            $this->db->update('utilisateur', [$field => $value], ['id' => $owner->getId()]);
            $transport = $this->createMock(PushTransport::class);
            $transport->expects(self::never())->method('send');
            self::assertSame(0, (new PushWorker($orm, $transport))->run());
            self::assertSame(0, $this->rowCount('push_subscription'));
            self::assertSame(0, $this->rowCount('push_outbox'));
        }
    }

    public function testEnqueueLocksOnlyRecipientDevicesAndSurvivesAlreadyDeletedSubscription(): void
    {
        self::createClient();
        $owner = $this->account();
        $other = $this->account();
        $push = self::getContainer()->get(PushService::class);
        $orm = self::getContainer()->get(OrmStore::class);
        foreach ([$owner, $owner, $other] as $user) {
            $push->subscribe($user->getId(), $this->subscription());
        }
        $second = DriverManager::getConnection($this->db->getParams());
        $second->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
        $notifications = self::getContainer()->get(NotificationService::class);
        $this->db->beginTransaction();
        try {
            $notifications->publish(
                $owner->getId(),
                'reservation',
                'Camille a rejoint le trajet aller du 2026-12-03 à 08:15.',
            );
            self::assertSame(2, $this->rowCount('push_outbox'));
            $otherSubscription = (int) $this->db->fetchOne(
                'SELECT id FROM push_subscription WHERE utilisateur_id = ?',
                [$other->getId()],
            );
            self::assertSame(1, $second->delete('push_subscription', ['id' => $otherSubscription]));
            $ownSubscription = (int) $this->db->fetchOne(
                'SELECT MIN(id) FROM push_subscription WHERE utilisateur_id = ?',
                [$owner->getId()],
            );
            try {
                $second->delete('push_subscription', ['id' => $ownSubscription]);
                self::fail('A concurrent deletion must wait for publication commit');
            } catch (LockWaitTimeoutException) {
                self::assertSame(2, $this->rowCount('push_outbox'));
            }
            $this->db->commit();
            self::assertSame(1, $second->delete('push_subscription', ['id' => $ownSubscription]));
            self::assertSame(1, $this->rowCount('push_outbox'));
            $this->db->beginTransaction();
            $orm->rows('push_subscription', ['utilisateur_id' => $owner->getId()]);
            $second->delete('push_subscription', ['utilisateur_id' => $owner->getId()]);
            $notifications->publish(
                $owner->getId(),
                'reservation_annulee',
                'Camille a quitté le trajet retour du 2026-12-03 à 17:15.',
            );
            $this->db->commit();
            self::assertSame(0, $this->rowCount('push_outbox'));
            self::assertSame(2, $this->rowCount('notification'));
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            $orm->manager()->clear();
            $second->close();
        }
    }

    public function testTemporaryStatusesAndExceptionsRetryThenSucceedWithAggregateDiagnostics(): void
    {
        self::createClient();
        $owner = $this->account();
        self::getContainer()->get(PushService::class)->subscribe($owner->getId(), $this->subscription());
        $orm = self::getContainer()->get(OrmStore::class);
        foreach ([408, 425, 429, new RuntimeException('Sensitive provider diagnostic')] as $failure) {
            self::getContainer()
                ->get(NotificationService::class)
                ->publish($owner->getId(), 'reservation', 'Camille a rejoint le trajet aller du 2026-12-03 à 08:15.');
            $attempts = 0;
            $transport = $this->createMock(PushTransport::class);
            $transport
                ->expects(self::exactly(2))
                ->method('send')
                ->willReturnCallback(static function (array $row) use (&$attempts, $failure): int {
                    self::assertSame('reservation', $row['type']);
                    self::assertStringContainsString('08:15', $row['contenu']);
                    self::assertGreaterThan(0, (int) $row['notification_id']);
                    if ($attempts++ === 0) {
                        if ($failure instanceof Throwable) {
                            throw $failure;
                        }
                        return $failure;
                    }
                    return 201;
                });
            $worker = new PushWorker($orm, $transport);
            self::assertSame(1, $worker->run());
            self::assertSame(['sent' => 0, 'retried' => 1, 'rejected' => 0, 'expired' => 0], $worker->statistics());
            self::assertSame(0, $worker->run());
            $this->db->executeStatement("UPDATE push_outbox SET disponible_le = '2020-01-01'");
            $command = new CommandTester(new PushSendCommand($worker));
            self::assertSame(0, $command->execute([]));
            self::assertStringContainsString('envoyés=1 reprises=0 rejets=0 expirés=0', $command->getDisplay());
            self::assertStringNotContainsString('Sensitive', $command->getDisplay());
            self::assertStringNotContainsString('Camille', $command->getDisplay());
            self::assertSame(0, $this->rowCount('push_outbox'));
        }
    }

    public function testMonotoneBudgetReservesNetworkTimeoutAndNetworkRequiresCommit(): void
    {
        self::createClient();
        $owner = $this->account();
        self::getContainer()->get(PushService::class)->subscribe($owner->getId(), $this->subscription());
        $notifications = self::getContainer()->get(NotificationService::class);
        $notifications->publish($owner->getId(), 'reservation', 'First message');
        $notifications->publish($owner->getId(), 'reservation_annulee', 'Second message');
        $time = 100.0;
        $transport = $this->createMock(PushTransport::class);
        $transport
            ->expects(self::once())
            ->method('send')
            ->willReturnCallback(static function () use (&$time): int {
                $time = 140.0;
                return 201;
            });
        $worker = new PushWorker(self::getContainer()->get(OrmStore::class), $transport, static function () use (
            &$time,
        ): float {
            return $time;
        });
        $this->db->beginTransaction();
        try {
            $worker->run();
            self::fail('No network is allowed before commit');
        } catch (LogicException) {
            self::assertSame(2, $this->rowCount('push_outbox'));
        } finally {
            $this->db->rollBack();
        }
        self::assertSame(1, $worker->run());
        self::assertSame(1, $this->rowCount('push_outbox'));
        self::assertSame(1, $worker->statistics()['sent']);
    }
}

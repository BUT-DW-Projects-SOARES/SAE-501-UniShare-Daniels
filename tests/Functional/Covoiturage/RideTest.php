<?php

namespace App\Tests\Functional\Covoiturage;

use App\Kernel;
use App\Security\User;
use App\Service\Covoiturage\RideService;
use App\Service\Covoiturage\RideTransaction;
use App\Service\Notification\NotificationService;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/RideCompatibilityTrait.php';
require_once __DIR__ . '/RideCreationTrait.php';
require_once __DIR__ . '/RideReservationsTrait.php';
require_once __DIR__ . '/RideStatisticsVolumeTrait.php';
require_once __DIR__ . '/RideReservationLocksTrait.php';
require_once __DIR__ . '/RideCalendarTrait.php';
require_once __DIR__ . '/RideDatesTrait.php';
require_once __DIR__ . '/RideCommunicationTrait.php';
require_once __DIR__ . '/RideInvitationsTrait.php';

final class RideTest extends TestCase
{
    use RideCompatibilityTrait;
    use RideCreationTrait;
    use RideReservationsTrait;
    use RideStatisticsVolumeTrait;
    use RideReservationLocksTrait;
    use RideCalendarTrait;
    use RideDatesTrait;
    use RideCommunicationTrait;
    use RideInvitationsTrait;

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

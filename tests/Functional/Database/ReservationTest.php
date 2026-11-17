<?php

namespace App\Tests\Functional\Database;

use App\Kernel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\TestCase;

final class ReservationTest extends TestCase
{
    private Kernel $kernel;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $this->connection = $this->kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $this->connection->fetchOne('SELECT DATABASE()'));
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection) && $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->kernel->shutdown();
    }

    public function testReservationConsumesAPlaceAndCanOnlyBeInsertedOnce(): void
    {
        $this->connection->insert('trajet', [
            'conducteur_id' => $this->insertTeacher(),
            'date_locale' => '2026-11-19',
            'sens' => 'aller',
            'heure_depart' => '07:15:00',
            'capacite' => 2,
            'statut' => 'ouvert',
        ]);
        $tripId = (int) $this->connection->lastInsertId();

        $reservation = [
            'trajet_id' => $tripId,
            'passager_id' => $this->insertTeacher(),
            'statut' => 'active',
            'reserve_le' => '2026-11-17 12:00:00',
        ];
        $this->connection->insert('reservation', $reservation);

        $remaining = $this->connection->fetchOne(
            "SELECT t.capacite - (SELECT COUNT(*) FROM reservation r WHERE r.trajet_id = t.id AND r.statut = 'active')
             FROM trajet t WHERE t.id = ?",
            [$tripId],
        );
        self::assertSame(1, (int) $remaining);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->connection->insert('reservation', $reservation);
    }

    private function insertTeacher(): int
    {
        $this->connection->insert('utilisateur', [
            'email' => bin2hex(random_bytes(8)) . '@example.invalid',
            'prenom' => 'Camille',
            'nom' => 'Test',
            'mot_de_passe_hash' => password_hash('test-fixture', PASSWORD_DEFAULT),
            'role' => 'ROLE_ENSEIGNANT',
            'cree_le' => '2026-11-17 12:00:00',
        ]);

        return (int) $this->connection->lastInsertId();
    }
}

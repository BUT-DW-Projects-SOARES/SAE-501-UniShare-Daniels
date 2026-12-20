<?php

namespace App\Tests\Functional\Admin;

use App\Kernel;
use App\Service\Admin\AdminData;
use Doctrine\DBAL\Connection;

trait AdminDataFixturesTrait
{
    private Kernel $kernel;
    private Connection $connection;
    private AdminData $admin;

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

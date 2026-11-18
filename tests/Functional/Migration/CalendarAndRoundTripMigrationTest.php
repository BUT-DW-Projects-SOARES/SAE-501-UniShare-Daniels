<?php

namespace App\Tests\Functional\Migration;

use App\Kernel;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Types\StringType;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Version;
use PHPUnit\Framework\TestCase;

final class CalendarAndRoundTripMigrationTest extends TestCase
{
    public function testIncompleteMigrationsResumeWithoutChangingExistingData(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        $source = $kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $source->fetchOne('SELECT DATABASE()'));
        $name = 'unishare_migration_' . bin2hex(random_bytes(8)) . '_test';
        $database = $source->quoteSingleIdentifier($name);
        $created = false;
        $temporary = null;
        try {
            $source->executeStatement(
                'CREATE DATABASE ' . $database . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
            );
            $created = true;
            $parameters = $source->getParams();
            unset($parameters['url']);
            $parameters['dbname'] = $name;
            $temporary = DriverManager::getConnection($parameters);
            self::assertSame($name, $temporary->fetchOne('SELECT DATABASE()'));

            $migrate = static function (string $revision) use ($temporary): void {
                $factory = DependencyFactory::fromConnection(
                    new ConfigurationArray([
                        'migrations_paths' => ['DoctrineMigrations' => dirname(__DIR__, 3) . '/migrations'],
                    ]),
                    new ExistingConnection($temporary),
                );
                $factory->getMetadataStorage()->ensureInitialized();
                $version = new Version('DoctrineMigrations\\Version' . $revision);
                $plan = $factory->getMigrationPlanCalculator()->getPlanUntilVersion($version);
                $factory->getMigrator()->migrate($plan, new MigratorConfiguration());
                self::assertSame(
                    (string) $version,
                    $temporary->fetchOne('SELECT version FROM doctrine_migration_versions WHERE version = ?', [
                        (string) $version,
                    ]),
                );
            };
            $migrate('20261117200000');
            $temporary->insert('utilisateur', [
                'id' => 1,
                'email' => 'migration@example.invalid',
                'prenom' => 'Test',
                'nom' => 'Migration',
                'mot_de_passe_hash' => 'fixture',
                'role' => 'ROLE_ENSEIGNANT',
                'cree_le' => '2026-11-17 12:00:00',
            ]);

            // Le premier DDL a été validé avant l’interruption de la migration ADE.
            $temporary->executeStatement('ALTER TABLE calendrier_ade ADD derniere_tentative_le DATETIME DEFAULT NULL');
            $temporary->insert('calendrier_ade', [
                'utilisateur_id' => 1,
                'url_ical_chiffree' => 'fixture',
                'statut_sync' => 'reussi',
                'derniere_tentative_le' => '2026-11-17 12:15:00',
            ]);
            $migrate('20261117210000');

            // Les deux DDL ont été validés avant l’écriture de la version aller-retour.
            $temporary->executeStatement('ALTER TABLE trajet ADD groupe_aller_retour VARCHAR(32) DEFAULT NULL');
            $temporary->executeStatement('CREATE INDEX ix_trajet_groupe_aller_retour ON trajet (groupe_aller_retour)');
            $temporary->insert('trajet', [
                'conducteur_id' => 1,
                'date_locale' => '2026-11-18',
                'sens' => 'aller',
                'heure_depart' => '07:30:00',
                'capacite' => 1,
                'statut' => 'ouvert',
                'groupe_aller_retour' => 'groupe-existant',
            ]);
            $migrate('20261117220000');

            $schema = $temporary->createSchemaManager();
            $calendar = $schema->introspectTable('calendrier_ade');
            $attempt = $calendar->getColumn('derniere_tentative_le');
            self::assertSame(
                'datetime',
                $temporary->fetchOne(
                    "SELECT DATA_TYPE FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'calendrier_ade'
                     AND COLUMN_NAME = 'derniere_tentative_le'",
                ),
            );
            self::assertFalse($attempt->getNotnull());
            self::assertNull($attempt->getDefault());
            self::assertSame(
                ['derniere_tentative_le'],
                $calendar->getIndex('ix_calendrier_ade_tentative')->getColumns(),
            );
            self::assertFalse($calendar->getIndex('ix_calendrier_ade_tentative')->isUnique());
            self::assertSame(
                '2026-11-17 12:15:00',
                $temporary->fetchOne('SELECT derniere_tentative_le FROM calendrier_ade'),
            );

            $ride = $schema->introspectTable('trajet');
            $group = $ride->getColumn('groupe_aller_retour');
            self::assertInstanceOf(StringType::class, $group->getType());
            self::assertSame(32, $group->getLength());
            self::assertFalse($group->getNotnull());
            self::assertNull($group->getDefault());
            self::assertSame(['groupe_aller_retour'], $ride->getIndex('ix_trajet_groupe_aller_retour')->getColumns());
            self::assertFalse($ride->getIndex('ix_trajet_groupe_aller_retour')->isUnique());
            self::assertSame('groupe-existant', $temporary->fetchOne('SELECT groupe_aller_retour FROM trajet'));
        } finally {
            $temporary?->close();
            if ($created) {
                $source->executeStatement('DROP DATABASE ' . $database);
            }
            $kernel->shutdown();
        }
    }
}

<?php

namespace App\Tests\Functional\Migration;

use App\Kernel;
use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\Migrations\Version\Version;
use PHPUnit\Framework\TestCase;

final class AccountTokenFinalizationMigrationTest extends TestCase
{
    public function testMigrationsPreserveOutcomesWhenDoctrineHasToReplayDdl(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        $source = $kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $source->fetchOne('SELECT DATABASE()'));
        $name = 'unishare_migration_' . bin2hex(random_bytes(8)) . '_test';
        self::assertMatchesRegularExpression('/^unishare_migration_[a-f0-9]{16}_test$/D', $name);
        $temporary = null;
        try {
            $source->executeStatement(
                'CREATE DATABASE ' .
                    $source->quoteSingleIdentifier($name) .
                    ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
            );
            $parameters = $source->getParams();
            unset($parameters['url']);
            $parameters['dbname'] = $name;
            $temporary = DriverManager::getConnection($parameters);
            self::assertSame($name, $temporary->fetchOne('SELECT DATABASE()'));
            $migrate = static function (Version $version) use ($temporary): void {
                $factory = DependencyFactory::fromConnection(
                    new ConfigurationArray([
                        'migrations_paths' => ['DoctrineMigrations' => dirname(__DIR__, 3) . '/migrations'],
                    ]),
                    new ExistingConnection($temporary),
                );
                $factory->getMetadataStorage()->ensureInitialized();
                $plan = $factory->getMigrationPlanCalculator()->getPlanUntilVersion($version);
                $factory->getMigrator()->migrate($plan, new MigratorConfiguration());
            };
            $replay = static function (Version $version) use ($temporary, $migrate): void {
                self::assertSame(
                    1,
                    $temporary->delete('doctrine_migration_versions', ['version' => (string) $version]),
                );
                $migrate($version);
                self::assertSame(
                    (string) $version,
                    $temporary->fetchOne('SELECT version FROM doctrine_migration_versions WHERE version = ?', [
                        (string) $version,
                    ]),
                );
            };
            $previous = new Version('DoctrineMigrations\\Version20261118030000');
            $current = new Version('DoctrineMigrations\\Version20261118040000');
            $migrate($previous);
            $confirmed = [
                ['jeton_id' => 1, 'envoye' => 1, 'disponible_le' => '2026-11-18 10:00:00'],
                ['jeton_id' => 2, 'envoye' => 0, 'disponible_le' => '2026-11-18 10:01:00'],
            ];
            foreach ($confirmed as $job) {
                $temporary->insert('jeton_finalisation', $job);
            }
            $replay($previous);
            self::assertSame(
                $confirmed,
                $temporary->fetchAllAssociative(
                    'SELECT jeton_id, envoye, disponible_le FROM jeton_finalisation ORDER BY jeton_id',
                ),
            );

            $migrate($current);
            $expected = array_map(static fn(array $job): array => $job + ['cree_le' => null], $confirmed);
            $fetch = static fn(): array => $temporary->fetchAllAssociative(
                'SELECT jeton_id, envoye, disponible_le, cree_le FROM jeton_finalisation ORDER BY jeton_id',
            );
            self::assertSame($expected, $fetch());
            $expected[] = $pending = [
                'jeton_id' => 3,
                'envoye' => null,
                'disponible_le' => '2026-11-18 11:02:00',
                'cree_le' => '2026-11-18 10:02:00',
            ];
            $temporary->insert('jeton_finalisation', $pending);
            $replay($current);
            self::assertSame($expected, $fetch());
        } finally {
            $temporary?->close();
            $source->executeStatement('DROP DATABASE IF EXISTS ' . $source->quoteSingleIdentifier($name));
            self::assertFalse(
                $source->fetchOne('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$name]),
            );
            $kernel->shutdown();
        }
    }
}

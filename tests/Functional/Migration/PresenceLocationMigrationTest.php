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

final class PresenceLocationMigrationTest extends TestCase
{
    public function testExistingExpirationIsBackfilledWithoutCreatingConsent(): void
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
            $factory = DependencyFactory::fromConnection(
                new ConfigurationArray([
                    'migrations_paths' => ['DoctrineMigrations' => dirname(__DIR__, 3) . '/migrations'],
                ]),
                new ExistingConnection($temporary),
            );
            $factory->getMetadataStorage()->ensureInitialized();
            $migrate = static function (string $version) use ($factory): void {
                $plan = $factory
                    ->getMigrationPlanCalculator()
                    ->getPlanUntilVersion(new Version('DoctrineMigrations\\Version' . $version));
                $factory->getMigrator()->migrate($plan, new MigratorConfiguration());
            };
            $migrate('20261117180000');
            $expiration = '2026-11-19 15:30:00';
            foreach ([$expiration, null] as $index => $until) {
                $temporary->insert('utilisateur', [
                    'email' => 'migration-' . $index . '@example.invalid',
                    'prenom' => 'Test',
                    'nom' => 'Migration',
                    'mot_de_passe_hash' => 'fixture',
                    'role' => 'ROLE_ENSEIGNANT',
                    'cree_le' => '2026-11-17 12:00:00',
                    'presence_iut_jusqua' => $until,
                ]);
            }
            $migrate('20261117190000');
            $rows = $temporary->fetchAllAssociative(
                'SELECT presence_lieu, presence_iut_jusqua FROM utilisateur ORDER BY id',
            );
            self::assertSame(
                [
                    ['presence_lieu' => 'iut', 'presence_iut_jusqua' => $expiration],
                    ['presence_lieu' => null, 'presence_iut_jusqua' => null],
                ],
                $rows,
            );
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

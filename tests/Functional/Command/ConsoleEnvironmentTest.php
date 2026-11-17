<?php

namespace App\Tests\Functional\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Les options CLI doivent primer sur un environnement de développement hérité. */
final class ConsoleEnvironmentTest extends TestCase
{
    #[DataProvider('environmentOptions')]
    public function testExplicitTestEnvironmentAndNoDebugOverrideInheritedDevelopment(array $options): void
    {
        $root = dirname(__DIR__, 3);
        $about = new Process(
            [PHP_BINARY, $root . '/bin/console', 'about', ...$options, '--no-debug', '--no-ansi'],
            $root,
            ['APP_ENV' => 'dev', 'APP_DEBUG' => '1'],
        );
        $about->mustRun();
        self::assertMatchesRegularExpression('/Environment\s+test\b/', $about->getOutput());
        self::assertMatchesRegularExpression('/Debug\s+false\b/', $about->getOutput());

        $database = new Process(
            [
                PHP_BINARY,
                $root . '/bin/console',
                'doctrine:query:sql',
                'SELECT DATABASE()',
                ...$options,
                '--no-debug',
                '--no-ansi',
            ],
            $root,
            ['APP_ENV' => 'dev', 'APP_DEBUG' => '1'],
        );
        $database->mustRun();
        self::assertMatchesRegularExpression('/\b[a-zA-Z0-9_]+_test\b/', $database->getOutput());
    }

    public static function environmentOptions(): array
    {
        return [
            'option longue' => [['--env=test']],
            'option courte' => [['-e', 'test']],
        ];
    }
}

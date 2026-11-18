<?php

namespace App\Tests\Unit\Notification;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 3) . '/deploy/qa-isolation.php';

final class ProductionQaIsolationTest extends TestCase
{
    private const QA_BASE = 'https://qa.example.invalid/unishare';
    private const QA_DATABASE = 'unishare_qa';
    private const LIVE_DATABASE = 'soares_sae501_covoia';

    public function testLiveDatabaseIsRefusedWithOnlyARead(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection
            ->expects(self::once())
            ->method('fetchOne')
            ->with('SELECT DATABASE()')
            ->willReturn(self::LIVE_DATABASE);
        $connection->expects(self::never())->method('executeStatement');
        $connection->expects(self::never())->method('transactional');

        $this->expectException(RuntimeException::class);
        assertQaDatabase($connection, self::QA_DATABASE);
    }

    public function testLiveDatabaseCannotBeConfiguredAsTheQaTarget(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('fetchOne');

        $this->expectException(RuntimeException::class);
        assertQaDatabase($connection, self::LIVE_DATABASE);
    }

    public function testDedicatedTargetMatchesTheRunningInstallation(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchOne')->willReturn(self::QA_DATABASE);

        assertQaDatabase($connection, self::QA_DATABASE);
        self::assertSame(self::QA_BASE, qaBaseUrl(self::QA_BASE . '/', self::QA_BASE));
    }

    public function testLiveHostCannotBeConfiguredAsTheQaTarget(): void
    {
        $url = 'https://SOARES.ETU.MMI-UNISTRA.FR./qa';
        $this->expectException(RuntimeException::class);
        qaBaseUrl($url, $url);
    }

    public function testQaHostMustMatchTheRunningInstallation(): void
    {
        $this->expectException(RuntimeException::class);
        qaBaseUrl('https://qa.example.invalid/other', self::QA_BASE);
    }

    public function testQaRedirectCanStayWithinTheConfiguredSite(): void
    {
        $url = self::QA_BASE . '/calendrier?date=2026-11-18';
        self::assertSame($url, qaRequestUrl(self::QA_BASE, $url));
    }

    public function testQaMailLinkUsesThePublishedOriginAndPath(): void
    {
        self::assertSame('/validation/fixture', qaMailPath(self::QA_BASE, self::QA_BASE . '/validation/fixture'));
        $this->expectException(RuntimeException::class);
        qaMailPath(self::QA_BASE, 'https://xx.example.invalid/unishare/validation/fixture');
    }

    #[DataProvider('foreignQaUrls')]
    public function testQaRedirectCannotLeaveTheConfiguredSite(string $url): void
    {
        $this->expectException(RuntimeException::class);
        qaRequestUrl(self::QA_BASE, $url);
    }

    public static function foreignQaUrls(): iterable
    {
        yield 'external host' => ['https://soares.etu.mmi-unistra.fr/unishare/'];
        yield 'other installation' => ['https://qa.example.invalid/unishare-other/'];
        yield 'parent directory' => [self::QA_BASE . '/../other'];
        yield 'encoded parent directory' => [self::QA_BASE . '/%2E%2E/other'];
    }
}

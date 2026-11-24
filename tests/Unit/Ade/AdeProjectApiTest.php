<?php

namespace App\Tests\Unit\Ade;

use App\Service\Ade\AdeProjectApi;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class AdeProjectApiTest extends TestCase
{
    public function testAcademicYearChangesAtMidnightInParis(): void
    {
        self::assertSame('2026-2027', AdeProjectApi::academicYear(new DateTimeImmutable('2027-08-31T21:59:59Z')));
        self::assertSame('2027-2028', AdeProjectApi::academicYear(new DateTimeImmutable('2027-08-31T22:00:00Z')));
    }

    public function testReadsOnlyTheUniqueLoadedUnistraProjectAndClosesTheSession(): void
    {
        $requests = [];
        $responses = [
            '<session id="fixture-id"/>',
            '<projects><project id="8" name="suaps 2026-2027" loaded="true"/>' .
            '<project id="4" name="Unistra 2025-2026" loaded="true"/>' .
            '<project id="7" name="Unistra 2026-2027" loaded="true"/></projects>',
            '<session/>',
        ];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (
            &$requests,
            &$responses,
        ): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame(0, $options['max_redirects']);
            self::assertStringStartsWith('https://adeconsgest.unistra.fr/jsp/webapi?', $url);

            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $headers = implode("\n", $options['headers']);
            $requests[] = $query;
            self::assertSame(
                $query['function'] === 'connect',
                str_contains(strtolower($headers), 'authorization: basic '),
            );

            return new MockResponse(array_shift($responses));
        });

        $api = new AdeProjectApi('reader', 'fixture', $http);
        self::assertSame('7', $api->projectId(new DateTimeImmutable('2026-11-24')));
        self::assertSame(
            [
                ['function' => 'connect'],
                ['function' => 'getProjects', 'detail' => '4', 'sessionId' => 'fixture-id'],
                ['function' => 'disconnect', 'detail' => '4', 'sessionId' => 'fixture-id'],
            ],
            $requests,
        );
    }

    #[DataProvider('invalidProjects')]
    public function testInvalidProjectListsPreserveTheFallbackAndStillCloseTheSession(string $xml): void
    {
        $http = new MockHttpClient([
            new MockResponse('<session id="fixture-id"/>'),
            new MockResponse($xml),
            new MockResponse('<session/>'),
        ]);
        $api = new AdeProjectApi('reader', 'fixture', $http);

        self::assertNull($api->projectId(new DateTimeImmutable('2026-11-24')));
        self::assertSame(3, $http->getRequestsCount());
    }

    public static function invalidProjects(): iterable
    {
        yield 'doublon' => [
            '<projects><project id="7" name="Unistra 2026-2027" loaded="true"/>' .
            '<project id="9" name="Unistra 2026-2027" loaded="true"/></projects>',
        ];
        yield 'déchargé' => ['<projects><project id="7" name="Unistra 2026-2027" loaded="false"/></projects>'];
        yield 'identifiant invalide' => [
            '<projects><project id="0" name="Unistra 2026-2027" loaded="true"/></projects>',
        ];
        yield 'autre projet' => ['<projects><project id="8" name="SUAPS 2026-2027" loaded="true"/></projects>'];
        yield 'dtd' => [
            '<!DOCTYPE projects [<!ENTITY x "Unistra 2026-2027">]>' .
            '<projects><project id="7" name="&x;" loaded="true"/></projects>',
        ];
        yield 'réponse tronquée' => ['<projects>'];
    }

    public function testDisabledApiPerformsNoRequest(): void
    {
        $http = new MockHttpClient();
        $api = new AdeProjectApi('reader', '', $http);
        self::assertNull($api->projectId(new DateTimeImmutable('2026-11-24')));
        self::assertSame(0, $http->getRequestsCount());
    }
}

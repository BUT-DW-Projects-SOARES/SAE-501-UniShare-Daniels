<?php

namespace App\Tests\Functional\Ade;

use App\Command\SyncCalendarsCommand;
use App\Service\Ade\AdeProjectApi;
use App\Service\Ade\CalendarImport;
use App\Service\Ade\ScheduledCalendarSync;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require_once __DIR__ . '/CalendarSyncFixturesTrait.php';
require_once __DIR__ . '/ConcurrentCalendarSyncTrait.php';

final class ScheduledCalendarSyncTest extends KernelTestCase
{
    use CalendarSyncFixturesTrait;
    use ConcurrentCalendarSyncTrait;

    public function testAcademicProjectRefreshHonorsDryRunAndKeepsTheLastIdOnFailure(): void
    {
        $url = 'https://adecons.unistra.fr/export&projectId=4?resources=123&project%49d=4&calType=ical';
        $calendar = $this->calendar($url);
        $now = new \DateTimeImmutable('2027-09-01T00:15:00+02:00');
        $this->orm->save(
            'parametre',
            ['cle' => 'ade_project_checked_at'],
            ['valeur' => (string) $now->modify('-30 minutes')->getTimestamp()],
        );
        $this->orm->save('parametre', ['cle' => 'ade_project_id'], ['valeur' => '5']);
        $year = '2027-2028';
        $apiHttp = new MockHttpClient([
            new MockResponse('<session id="fixture"/>'),
            new MockResponse('<projects><project id="7" name="Unistra ' . $year . '" loaded="true"/></projects>'),
            new MockResponse('<session/>'),
            new MockResponse('', ['http_code' => 503]),
        ]);
        $icalHttp = new MockHttpClient(function (string $method, string $target): MockResponse {
            self::assertSame(
                'https://adecons.unistra.fr/export&projectId=4?resources=123&projectId=7&calType=ical',
                $target,
            );
            return new MockResponse($this->ical());
        });
        $import = new CalendarImport($this->orm, 'fixture-key', $icalHttp);
        $worker = new ScheduledCalendarSync($this->orm, $import, new AdeProjectApi('reader', 'fixture', $apiHttp));

        self::assertSame(1, $worker->run(dryRun: true, now: $now)['selectionnes']);
        self::assertSame(0, $apiHttp->getRequestsCount());
        self::assertSame(1, $worker->run(now: $now)['reussi']);
        self::assertSame($url, $import->link((int) $calendar['utilisateur_id']));
        $worker->run(now: $now);
        self::assertSame(3, $apiHttp->getRequestsCount());

        $this->orm->update('calendrier_ade', ['derniere_tentative_le' => null], ['id' => $calendar['id']]);
        $result = $worker->run(now: $now->modify('+1 hour'));
        self::assertSame(1, $result['reussi']);
        self::assertFalse($result['projet_actualise']);
        self::assertSame('7', $this->orm->one('parametre', ['cle' => 'ade_project_id'])['valeur']);
        self::assertSame(4, $apiHttp->getRequestsCount());
    }

    public function testChangedAndCancelledCoursesReplaceWithoutNewLink(): void
    {
        $calendar = $this->calendar();
        $cipher = $calendar['url_ical_chiffree'];
        $this->oldCourse($calendar);
        $this->orm->update(
            'creneau_cours',
            ['uid_ical' => hash('sha256', 'changed')],
            ['calendrier_id' => $calendar['id']],
        );
        $cancelled = $this->orm->rows('creneau_cours', ['calendrier_id' => $calendar['id']])[0];
        unset($cancelled['id']);
        $cancelled['uid_ical'] = hash('sha256', 'cancelled');
        $this->orm->insert('creneau_cours', $cancelled);
        $sync = $this->worker(fn(): MockResponse => new MockResponse($this->ical()));
        self::assertSame(1, $sync->run()['reussi']);
        $courses = $this->orm->rows('creneau_cours', ['calendrier_id' => $calendar['id']]);
        self::assertCount(1, $courses);
        self::assertSame(hash('sha256', 'changed'), $courses[0]['uid_ical']);
        self::assertStringEndsWith('10:00:00', $courses[0]['debut_utc']);
        $current = $this->orm->one('calendrier_ade', ['id' => $calendar['id']]);
        self::assertNotSame($cipher, $current['url_ical_chiffree']);
        self::assertSame(
            'https://adecons.unistra.fr/export?resource=private',
            (new CalendarImport($this->orm, 'fixture-key'))->link((int) $calendar['utilisateur_id']),
        );
        self::assertNotNull($current['derniere_tentative_le']);
        self::assertNotNull($current['derniere_reussite_le']);
        self::assertSame(0, $sync->run()['selectionnes']);
    }

    public function testFailuresPreserveCoursesAndLastSuccessAndContinueBatch(): void
    {
        $first = $this->calendar();
        $this->oldCourse($first);
        $second = $this->calendar();
        $this->oldCourse($second);
        $third = $this->calendar();
        $db = $this->orm->connection();
        $db->update('calendrier_ade', ['derniere_reussite_le' => '2020-01-01 00:00:00'], ['id' => $first['id']]);
        $responses = [
            new MockResponse('', ['http_code' => 503]),
            new MockResponse('invalid'),
            new MockResponse($this->ical()),
        ];
        $sync = $this->worker(static function () use (&$responses): MockResponse {
            return array_shift($responses);
        });
        $result = $sync->run();
        self::assertSame(2, $result['echec']);
        self::assertSame(1, $result['reussi']);
        foreach ([$first, $second] as $calendar) {
            self::assertCount(1, $this->orm->rows('creneau_cours', ['calendrier_id' => $calendar['id']]));
            $current = $this->orm->one('calendrier_ade', ['id' => $calendar['id']]);
            self::assertSame('echec', $current['statut_sync']);
            self::assertNotNull($current['derniere_tentative_le']);
        }
        self::assertSame(
            '2020-01-01 00:00:00',
            $this->orm->one('calendrier_ade', ['id' => $first['id']])['derniere_reussite_le'],
        );
        self::assertSame('reussi', $this->orm->one('calendrier_ade', ['id' => $third['id']])['statut_sync']);
    }

    public function testWrongKeyPreservesTheLinkAndAllowsASubsequentImport(): void
    {
        $calendar = $this->calendar();
        $this->oldCourse($calendar);
        $lastSuccess = '2020-01-01 09:00:00';
        $this->orm->update('calendrier_ade', ['derniere_reussite_le' => $lastSuccess], ['id' => $calendar['id']]);
        $id = (int) $calendar['utilisateur_id'];
        $http = new MockHttpClient([]);
        $worker = new ScheduledCalendarSync($this->orm, new CalendarImport($this->orm, 'wrong-key', $http));

        self::assertSame(1, $worker->run()['echec']);
        self::assertSame(0, $http->getRequestsCount());
        $current = $this->orm->one('calendrier_ade', ['id' => $calendar['id']]);
        self::assertSame($calendar['url_ical_chiffree'], $current['url_ical_chiffree']);
        self::assertSame($lastSuccess, $current['derniere_reussite_le']);
        self::assertNotNull($current['derniere_tentative_le']);
        self::assertSame('echec', $current['statut_sync']);
        self::assertCount(1, $this->orm->rows('creneau_cours', ['calendrier_id' => $calendar['id']]));
        self::assertSame(0, $worker->run()['selectionnes']);

        $valid = new CalendarImport($this->orm, 'fixture-key', new MockHttpClient(new MockResponse($this->ical())));
        self::assertSame('https://adecons.unistra.fr/export?resource=private', $valid->link($id));
        $this->orm->update(
            'calendrier_ade',
            ['derniere_tentative_le' => '2020-01-01 00:00:00'],
            ['id' => $calendar['id']],
        );
        self::assertSame(1, (new ScheduledCalendarSync($this->orm, $valid))->run()['reussi']);
    }

    public function testSqlSessionLossStopsTheBatchBeforeTheNextDownload(): void
    {
        $this->calendar();
        $this->calendar();
        $db = $this->orm->connection();
        $observer = DriverManager::getConnection($db->getParams());
        self::assertStringEndsWith('_test', (string) $observer->fetchOne('SELECT DATABASE()'));
        $session = (int) $db->fetchOne('SELECT CONNECTION_ID()');
        self::assertNotSame((int) $observer->fetchOne('SELECT CONNECTION_ID()'), $session);
        $lock = hash('sha256', $db->getDatabase() . ':ade-scheduled-sync');
        $sync = $this->worker(function () use ($observer, $lock, $session): MockResponse {
            self::assertSame($session, (int) $observer->fetchOne('SELECT IS_USED_LOCK(?)', [$lock]));
            $observer->executeStatement('KILL CONNECTION ' . $session);
            return new MockResponse($this->ical());
        });

        try {
            $tester = new CommandTester(new SyncCalendarsCommand($sync));
            self::assertSame(1, $tester->execute([]));
            self::assertStringContainsString(
                'Connexion SQL perdue pendant la synchronisation ADE.',
                $tester->getDisplay(),
            );
            self::assertFalse($db->isConnected());
            self::assertSame(1, $this->calls);
            self::assertSame(1, (int) $observer->fetchOne('SELECT GET_LOCK(?, 5)', [$lock]));
            self::assertSame(1, (int) $observer->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]));
        } finally {
            $observer->close();
        }
    }

    public function testDryRunAndInvalidOptionsNeverDownloadOrWrite(): void
    {
        $calendar = $this->calendar();
        $sync = $this->worker(fn(): MockResponse => new MockResponse($this->ical()));
        $tester = new CommandTester(new SyncCalendarsCommand($sync));
        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        self::assertStringContainsString('1 calendrier(s)', $tester->getDisplay());
        foreach (['0', '101', '-1', '1.5', 'abc', ''] as $limit) {
            self::assertSame(2, $tester->execute(['--limit' => $limit]));
        }
        self::assertSame(0, $this->calls);
        self::assertSame($calendar, $this->orm->one('calendrier_ade', ['id' => $calendar['id']]));
        self::assertStringNotContainsString('https://', $tester->getDisplay());
    }

    public function testEligibilityAndEmptyDemoLinksDoNotDownload(): void
    {
        $db = $this->orm->connection();
        foreach (
            [
                'suspendu_le' => '2020-01-01',
                'anonymise_le' => '2020-01-01',
                'email_verifie_le' => null,
                'approuve_le' => null,
            ]
            as $field => $value
        ) {
            $calendar = $this->calendar();
            $values = [$field => $value];
            if ($field === 'email_verifie_le') {
                $values['approuve_le'] = null;
            }
            $db->update('utilisateur', $values, ['id' => $calendar['utilisateur_id']]);
        }
        $demo = $this->calendar();
        $db->update('calendrier_ade', ['url_ical_chiffree' => ''], ['id' => $demo['id']]);
        $recent = $this->calendar();
        $db->update('calendrier_ade', ['derniere_tentative_le' => gmdate('Y-m-d H:i:s')], ['id' => $recent['id']]);
        self::assertSame(
            0,
            $this->worker(fn(): MockResponse => new MockResponse($this->ical()))->run()['selectionnes'],
        );
        self::assertSame(0, $this->calls);
    }

    public function testBatchLimitFairnessBudgetAndReleasedLock(): void
    {
        $first = $this->calendar();
        $second = $this->calendar();
        $third = $this->calendar();
        $this->orm
            ->connection()
            ->update('calendrier_ade', ['derniere_tentative_le' => '2020-01-01'], ['id' => $first['id']]);
        $sync = $this->worker(fn(): MockResponse => new MockResponse($this->ical()));
        self::assertSame(1, $sync->run(1)['reussi']);
        self::assertNull($this->orm->one('calendrier_ade', ['id' => $first['id']])['derniere_reussite_le']);
        self::assertNotNull($this->orm->one('calendrier_ade', ['id' => $second['id']])['derniere_reussite_le']);
        $ticks = [0.0, 0.0, 285.0];
        $result = $sync->run(20, false, static function () use (&$ticks): float {
            return array_shift($ticks);
        });
        self::assertSame(1, $result['reussi']);
        self::assertNotNull($this->orm->one('calendrier_ade', ['id' => $third['id']])['derniere_reussite_le']);
        self::assertSame(1, $sync->run()['reussi']);
        self::assertSame(3, $this->calls);
    }

    public function testOtherConnectionLockPreventsBatchAndIsReleasedAfterRun(): void
    {
        $this->calendar();
        $db = $this->orm->connection();
        $other = DriverManager::getConnection($db->getParams());
        $name = hash('sha256', $db->getDatabase() . ':ade-scheduled-sync');
        $sync = $this->worker(fn(): MockResponse => new MockResponse($this->ical()));
        try {
            self::assertSame(1, (int) $other->fetchOne('SELECT GET_LOCK(?, 0)', [$name]));
            self::assertTrue($sync->run()['verrouille']);
            self::assertSame(0, (new CommandTester(new SyncCalendarsCommand($sync)))->execute([]));
            self::assertSame(0, $this->calls);
            $other->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
            self::assertSame(1, $sync->run()['reussi']);
            self::assertSame(1, (int) $other->fetchOne('SELECT GET_LOCK(?, 0)', [$name]));
        } finally {
            $other->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
            $other->close();
        }
    }

    public function testDefaultBatchIsTwentyAndUnexpectedFailureReleasesLock(): void
    {
        for ($i = 0; $i < 21; ++$i) {
            $this->calendar();
        }
        $sync = $this->worker(fn(): MockResponse => new MockResponse($this->ical()));
        self::assertSame(20, $sync->run()['reussi']);
        self::assertSame(20, $this->calls);
        $clockCalls = 0;
        try {
            $sync->run(20, false, static function () use (&$clockCalls): float {
                if (++$clockCalls > 1) {
                    throw new \RuntimeException('fixture');
                }
                return 0;
            });
            self::fail('Clock failure must escape the batch.');
        } catch (\RuntimeException) {
            $other = DriverManager::getConnection($this->orm->connection()->getParams());
            $name = hash('sha256', $other->getDatabase() . ':ade-scheduled-sync');
            try {
                self::assertSame(1, (int) $other->fetchOne('SELECT GET_LOCK(?, 0)', [$name]));
            } finally {
                $other->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
                $other->close();
            }
        }
    }

    public function testCommandReturnsFailureAfterProcessingTheWholeMixedBatch(): void
    {
        $this->calendar();
        $this->calendar();
        $responses = [new MockResponse('invalid'), new MockResponse($this->ical())];
        $sync = $this->worker(static function () use (&$responses): MockResponse {
            return array_shift($responses);
        });
        $tester = new CommandTester(new SyncCalendarsCommand($sync));
        self::assertSame(1, $tester->execute([]));
        self::assertSame(2, $this->calls);
        self::assertStringContainsString('1 réussi(s), 1 échec(s)', $tester->getDisplay());
        self::assertSame(0, $tester->execute([]));
        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        self::assertSame(2, $this->calls);
    }
}

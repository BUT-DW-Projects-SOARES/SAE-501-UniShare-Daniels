<?php

namespace App\Tests\Functional\Account;

use App\Kernel;
use App\Service\Ade\CalendarImport;
use App\Service\Admin\AdminSettings;
use App\Service\Persistence\OrmStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CalendarSyncTest extends TestCase
{
    public function testSyncReplacesCoursesInBatchesAndPreservesThemWhenTheNextExportIsInvalid(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        $orm = new OrmStore($kernel->getContainer()->get('doctrine'));
        $db = $orm->connection();
        self::assertStringEndsWith('_test', $db->fetchOne('SELECT DATABASE()'));
        $db->beginTransaction();
        try {
            $orm->delete('parametre', ['cle' => 'ade_project_id']);
            $orm->save('parametre', ['cle' => AdminSettings::ADE_ROOM_ALIASES], ['valeur' => 'A2TP99_GEII']);
            $user = $orm->insert('utilisateur', [
                'email' => bin2hex(random_bytes(8)) . '@example.invalid',
                'prenom' => 'Camille',
                'nom' => 'Test',
                'mot_de_passe_hash' => 'fixture',
                'role' => 'ROLE_ENSEIGNANT',
                'cree_le' => '2020-01-01 00:00:00',
            ]);
            $calendar = $orm->save(
                'calendrier_ade',
                ['utilisateur_id' => $user->getId()],
                ['url_ical_chiffree' => '', 'statut_sync' => 'en_attente'],
            );
            $orm->insert('creneau_cours', [
                'calendrier_id' => $calendar->getId(),
                'uid_ical' => 'old',
                'identifiant_occurrence' => 'once',
                'date_locale' => '2020-01-01',
                'debut_utc' => '2020-01-01 07:00:00',
                'fin_utc' => '2020-01-01 08:00:00',
            ]);
            $date = (new \DateTimeImmutable('tomorrow'))->format('Ymd');
            $contents = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//Test//FR\r\n";
            for ($index = 0; $index < 230; ++$index) {
                $location = $index === 0 ? 'A2TP99_GEII' : 'IUT Haguenau';
                $contents .= "BEGIN:VEVENT\r\nUID:course-$index\r\nDTSTART:{$date}T070000Z\r\nDTEND:{$date}T080000Z\r\nLOCATION:$location\r\nEND:VEVENT\r\n";
            }
            $invalidDates =
                "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//Test//FR\r\nBEGIN:VEVENT\r\nUID:invalid-date\r\n" .
                "DTSTART:20261131T080000Z\r\nDTEND:20261131T090000Z\r\nLOCATION:Haguenau\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
            $eventHeader = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//UniShare//Test//FR\r\nBEGIN:VEVENT\r\n";
            $eventFooter = "LOCATION:Haguenau\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
            $responses = [
                $contents . "END:VCALE\r\n NDAR\r\n",
                $contents,
                'invalid calendar',
                "BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n",
                $invalidDates,
                $eventHeader . "DTSTART:{$date}T080000Z\r\nDTEND:{$date}T090000Z\r\n" . $eventFooter,
                $eventHeader . "UID:reversed\r\nDTSTART:{$date}T080000Z\r\nDTEND:{$date}T070000Z\r\n" . $eventFooter,
                $contents .
                "BEGIN:VEVENT\r\nUID:course-1\r\nDTSTART:{$date}T090000Z\r\nDTEND:{$date}T100000Z\r\n" .
                $eventFooter,
            ];
            $calls = 0;
            $http = new MockHttpClient(static function (string $method, string $url, array $options) use (
                &$responses,
                &$calls,
            ): MockResponse {
                ++$calls;
                self::assertSame('GET', $method);
                self::assertSame('https://adecons.unistra.fr/export?projectId=1', $url);
                self::assertSame(0, $options['max_redirects']);
                self::assertEquals(8, $options['timeout']);
                self::assertEquals(15, $options['max_duration']);
                return new MockResponse(array_shift($responses));
            });
            $import = new CalendarImport($orm, 'fixture-key', $http);
            self::assertSame(230, $import->sync($user->getId(), 'https://adecons.unistra.fr/export?projectId=1'));
            $rows = $orm->rows('creneau_cours', ['calendrier_id' => $calendar->getId()], ['id' => 'ASC']);
            self::assertCount(230, $rows);
            self::assertNotContains('old', array_column($rows, 'uid_ical'));
            $success = $orm->one('calendrier_ade', ['id' => $calendar->getId()]);
            self::assertSame('reussi', $success['statut_sync']);
            self::assertNotNull($success['derniere_reussite_le']);
            self::assertSame('https://adecons.unistra.fr/export?projectId=1', $import->link($user->getId()));
            foreach (
                [
                    'Truncated',
                    'Invalid',
                    'Missing metadata',
                    'Impossible dates',
                    'Missing UID',
                    'Reversed times',
                    'Duplicate master',
                ]
                as $status
            ) {
                try {
                    $import->sync($user->getId(), 'https://adecons.unistra.fr/export?projectId=1');
                    self::fail($status . ' iCal must fail.');
                } catch (\DomainException) {
                    self::assertSame(
                        $rows,
                        $orm->rows('creneau_cours', ['calendrier_id' => $calendar->getId()], ['id' => 'ASC']),
                    );
                    $failure = $orm->one('calendrier_ade', ['id' => $calendar->getId()]);
                    self::assertSame('echec', $failure['statut_sync']);
                    self::assertSame($success['derniere_reussite_le'], $failure['derniere_reussite_le']);
                }
            }
            try {
                $import->sync($user->getId(), 'https://example.invalid/export');
                self::fail('Foreign host must be refused.');
            } catch (\DomainException) {
                self::assertSame(8, $calls);
            }
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $kernel->shutdown();
        }
    }
}

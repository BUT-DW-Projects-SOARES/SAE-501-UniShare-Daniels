<?php

namespace App\Tests\Functional\Ade;

use App\Service\Ade\CalendarImport;
use App\Service\Ade\ScheduledCalendarSync;
use App\Service\Persistence\OrmStore;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

trait CalendarSyncFixturesTrait
{
    private OrmStore $orm;
    private int $calls = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->orm = self::getContainer()->get(OrmStore::class);
        $db = $this->orm->connection();
        self::assertStringEndsWith('_test', $db->fetchOne('SELECT DATABASE()'));
        $db->beginTransaction();
        $db->executeStatement('UPDATE calendrier_ade SET derniere_tentative_le = UTC_TIMESTAMP()');
    }

    protected function tearDown(): void
    {
        $db = $this->orm->connection();
        if ($db->isTransactionActive()) {
            $db->rollBack();
        }
        parent::tearDown();
    }

    private function worker(callable $response): ScheduledCalendarSync
    {
        $http = new MockHttpClient(function () use ($response): MockResponse {
            ++$this->calls;
            return $response();
        });
        return new ScheduledCalendarSync($this->orm, new CalendarImport($this->orm, 'fixture-key', $http));
    }

    private function calendar(string $url = 'https://adecons.unistra.fr/export?resource=private'): array
    {
        $user = $this->orm->insert('utilisateur', [
            'email' => bin2hex(random_bytes(12)) . '@example.invalid',
            'prenom' => 'Fixture',
            'nom' => 'ADE',
            'role' => 'ROLE_ENSEIGNANT',
            'mot_de_passe_hash' => 'unused',
            'cree_le' => '2020-01-01',
            'email_verifie_le' => '2020-01-01',
            'approuve_le' => '2020-01-01',
        ]);
        $http = new MockHttpClient(
            new MockResponse("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Fixture//FR\r\nEND:VCALENDAR\r\n"),
        );
        (new CalendarImport($this->orm, 'fixture-key', $http))->sync($user->getId(), $url);
        $this->orm->update(
            'calendrier_ade',
            ['derniere_tentative_le' => null, 'derniere_reussite_le' => null],
            ['utilisateur_id' => $user->getId()],
        );
        return $this->orm->one('calendrier_ade', ['utilisateur_id' => $user->getId()]);
    }

    private function oldCourse(array $calendar): void
    {
        $this->orm->insert('creneau_cours', [
            'calendrier_id' => $calendar['id'],
            'uid_ical' => 'old',
            'identifiant_occurrence' => 'once',
            'date_locale' => '2020-01-01',
            'debut_utc' => '2020-01-01 07:00:00',
            'fin_utc' => '2020-01-01 08:00:00',
        ]);
    }

    private function ical(): string
    {
        $date = (new \DateTimeImmutable('tomorrow'))->format('Ymd');
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Fixture//FR\r\nBEGIN:VEVENT\r\nUID:changed\r\nDTSTART:{$date}T100000Z\r\nDTEND:{$date}T110000Z\r\nLOCATION:IUT Haguenau\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nUID:cancelled\r\nSTATUS:CANCELLED\r\nDTSTART:{$date}T120000Z\r\nDTEND:{$date}T130000Z\r\nLOCATION:IUT Haguenau\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }
}

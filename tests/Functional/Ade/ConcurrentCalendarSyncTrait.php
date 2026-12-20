<?php

namespace App\Tests\Functional\Ade;

use App\Service\Ade\CalendarImport;
use App\Service\Ade\ScheduledCalendarSync;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

trait ConcurrentCalendarSyncTrait
{
    public function testDeletedAndReplacedLinksWinDuringSuccessfulOrFailedDownload(): void
    {
        foreach (['delete', 'replace', 'delete-error', 'replace-error'] as $mode) {
            $calendar = $this->calendar();
            $import = new CalendarImport($this->orm, 'fixture-key');
            $sync = $this->worker(function () use ($calendar, $mode, $import): MockResponse {
                self::assertSame(1, $this->orm->connection()->getTransactionNestingLevel());
                self::assertNotNull(
                    $this->orm->one('calendrier_ade', ['id' => $calendar['id']])['derniere_tentative_le'],
                );
                if (str_starts_with($mode, 'delete')) {
                    $import->remove((int) $calendar['utilisateur_id']);
                } else {
                    $this->orm->connection()->update(
                        'calendrier_ade',
                        [
                            'url_ical_chiffree' => 'replacement',
                            'statut_sync' => 'en_attente',
                            'derniere_tentative_le' => null,
                        ],
                        ['id' => $calendar['id']],
                    );
                }
                return new MockResponse(str_ends_with($mode, 'error') ? 'invalid' : $this->ical());
            });
            self::assertSame(1, $sync->run()['ignore']);
            $current = $this->orm->one('calendrier_ade', ['id' => $calendar['id']]);
            if (str_starts_with($mode, 'delete')) {
                self::assertNull($current);
            } else {
                self::assertSame('replacement', $current['url_ical_chiffree']);
                self::assertNull($current['derniere_tentative_le']);
                $import->remove((int) $calendar['utilisateur_id']);
            }
            self::assertSame([], $this->orm->rows('creneau_cours', ['calendrier_id' => $calendar['id']]));
        }
    }

    public function testSuspensionAfterSelectionPreventsNextDownload(): void
    {
        $this->calendar();
        $second = $this->calendar();
        $sync = $this->worker(function () use ($second): MockResponse {
            $this->orm
                ->connection()
                ->update('utilisateur', ['suspendu_le' => '2020-01-01'], ['id' => $second['utilisateur_id']]);
            return new MockResponse($this->ical());
        });
        $result = $sync->run();
        self::assertSame(1, $result['reussi']);
        self::assertSame(1, $result['ignore']);
        self::assertSame(1, $this->calls);
    }

    public function testManualSyncAlsoPreservesConcurrentDeletionReplacementAndAnonymisation(): void
    {
        foreach (['delete', 'replace', 'anonymise'] as $mode) {
            $calendar = $this->calendar();
            $http = new MockHttpClient(function () use ($calendar, $mode): MockResponse {
                if ($mode === 'delete') {
                    (new CalendarImport($this->orm, 'fixture-key'))->remove((int) $calendar['utilisateur_id']);
                } elseif ($mode === 'replace') {
                    $this->orm
                        ->connection()
                        ->update('calendrier_ade', ['url_ical_chiffree' => 'replacement'], ['id' => $calendar['id']]);
                } else {
                    $this->orm
                        ->connection()
                        ->update(
                            'utilisateur',
                            ['anonymise_le' => '2020-01-01'],
                            ['id' => $calendar['utilisateur_id']],
                        );
                    (new CalendarImport($this->orm, 'fixture-key'))->remove((int) $calendar['utilisateur_id']);
                }
                return new MockResponse($this->ical());
            });
            try {
                (new CalendarImport($this->orm, 'fixture-key', $http))->sync(
                    (int) $calendar['utilisateur_id'],
                    'https://adecons.unistra.fr/replacement',
                );
                self::fail('Obsolete manual import must be ignored.');
            } catch (\DomainException) {
                $current = $this->orm->one('calendrier_ade', ['id' => $calendar['id']]);
                if ($mode === 'replace') {
                    self::assertSame('replacement', $current['url_ical_chiffree']);
                } else {
                    self::assertNull($current);
                }
            }
        }
    }

    public function testNewerManualClaimWinsOverScheduledAndManualResponsesEvenWithSameUrl(): void
    {
        foreach (['scheduled', 'manual', 'manual-error'] as $mode) {
            $calendar = $this->calendar();
            $userId = (int) $calendar['utilisateur_id'];
            $url = 'https://adecons.unistra.fr/export?resource=private';
            $newContents = str_replace('UID:changed', 'UID:newest', $this->ical());
            $newImport = new CalendarImport(
                $this->orm,
                'fixture-key',
                new MockHttpClient(new MockResponse($newContents)),
            );
            $oldHttp = new MockHttpClient(function () use ($newImport, $userId, $url, $mode): MockResponse {
                self::assertSame(1, $newImport->sync($userId, $url));
                return new MockResponse($mode === 'manual-error' ? 'invalid' : $this->ical());
            });
            $oldImport = new CalendarImport($this->orm, 'fixture-key', $oldHttp);
            if ($mode === 'scheduled') {
                self::assertSame('ignore', $oldImport->syncExisting($calendar));
            } else {
                try {
                    $oldImport->sync($userId, $url);
                    self::fail('An older manual response must be ignored.');
                } catch (\DomainException) {
                    self::assertSame(
                        'reussi',
                        $this->orm->one('calendrier_ade', ['id' => $calendar['id']])['statut_sync'],
                    );
                }
            }
            $courses = $this->orm->rows('creneau_cours', ['calendrier_id' => $calendar['id']]);
            self::assertCount(1, $courses);
            self::assertSame(hash('sha256', 'newest'), $courses[0]['uid_ical']);
            self::assertSame($url, $newImport->link($userId));
        }
    }

    public function testManualClaimInvalidatesPreviouslySelectedCronAndRecentClaimsAreNotSelectedAgain(): void
    {
        $calendar = $this->calendar();
        $scheduledCalls = 0;
        $scheduled = new CalendarImport(
            $this->orm,
            'fixture-key',
            new MockHttpClient(function () use (&$scheduledCalls): MockResponse {
                ++$scheduledCalls;
                return new MockResponse($this->ical());
            }),
        );
        $http = new MockHttpClient(function () use ($calendar, $scheduled): MockResponse {
            self::assertSame('ignore', $scheduled->syncExisting($calendar));
            $claimed = $this->orm->one('calendrier_ade', ['id' => $calendar['id']]);
            self::assertNotSame($calendar['url_ical_chiffree'], $claimed['url_ical_chiffree']);
            self::assertSame('ignore', $scheduled->syncExisting($claimed));
            self::assertSame(0, (new ScheduledCalendarSync($this->orm, $scheduled))->run()['selectionnes']);
            return new MockResponse($this->ical());
        });
        $manual = new CalendarImport($this->orm, 'fixture-key', $http);
        self::assertSame(
            1,
            $manual->sync((int) $calendar['utilisateur_id'], 'https://adecons.unistra.fr/export?new-user-link=private'),
        );
        self::assertSame(0, $scheduledCalls);
        self::assertSame(
            'https://adecons.unistra.fr/export?new-user-link=private',
            $manual->link((int) $calendar['utilisateur_id']),
        );
    }

    public function testARefreshClaimAfterThirtyMinutesInvalidatesAnOlderManualDownload(): void
    {
        $calendar = $this->calendar();
        $userId = (int) $calendar['utilisateur_id'];
        $url = 'https://adecons.unistra.fr/export?resource=private';
        $fresh = str_replace('UID:changed', 'UID:scheduled-newest', $this->ical());
        $scheduled = new CalendarImport($this->orm, 'fixture-key', new MockHttpClient(new MockResponse($fresh)));
        $oldHttp = new MockHttpClient(function () use ($calendar, $scheduled): MockResponse {
            $this->orm->update(
                'calendrier_ade',
                ['derniere_tentative_le' => gmdate('Y-m-d H:i:s', time() - 86401)],
                ['id' => $calendar['id']],
            );
            self::assertSame(
                'reussi',
                $scheduled->syncExisting($this->orm->one('calendrier_ade', ['id' => $calendar['id']])),
            );
            return new MockResponse($this->ical());
        });
        try {
            (new CalendarImport($this->orm, 'fixture-key', $oldHttp))->sync($userId, $url);
            self::fail('The older download must not overwrite a newer refresh.');
        } catch (\DomainException) {
            $courses = $this->orm->rows('creneau_cours', ['calendrier_id' => $calendar['id']]);
            self::assertCount(1, $courses);
            self::assertSame(hash('sha256', 'scheduled-newest'), $courses[0]['uid_ical']);
        }
    }

    public function testInactiveAccountsCannotClaimOrCompleteAManualImport(): void
    {
        foreach (['suspendu_le', 'anonymise_le'] as $field) {
            $calendar = $this->calendar();
            $userId = (int) $calendar['utilisateur_id'];
            $httpCalls = 0;
            $http = new MockHttpClient(function () use (&$httpCalls): MockResponse {
                ++$httpCalls;
                return new MockResponse($this->ical());
            });
            $this->orm->connection()->update('utilisateur', [$field => '2020-01-01'], ['id' => $userId]);
            try {
                (new CalendarImport($this->orm, 'fixture-key', $http))->sync(
                    $userId,
                    'https://adecons.unistra.fr/export',
                );
                self::fail('Inactive account must not start a download.');
            } catch (\DomainException) {
                self::assertSame(0, $httpCalls);
                self::assertSame($calendar, $this->orm->one('calendrier_ade', ['id' => $calendar['id']]));
            }
        }
    }
}

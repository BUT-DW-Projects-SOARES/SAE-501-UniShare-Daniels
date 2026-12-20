<?php

namespace App\Tests\Functional\Covoiturage;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

trait RideCompatibilityTrait
{
    public function testPresenceNormalizesClockRollbackAndKeepsOrdinaryAndSummerCivilTimes(): void
    {
        $teacher = $this->teacher();
        $calendar = $this->database->fetchOne('SELECT id FROM calendrier_ade WHERE utilisateur_id = ?', [$teacher]);
        foreach (
            [
                ['2026-10-25', '00:45:00', '01:15:00', [['02:00', '02:15'], ['02:45', '03:00']], 120, 180],
                ['2026-10-25', '00:15:00', '01:45:00', [['02:00', '03:00']], 120, 180],
                ['2026-10-25', '00:45:00', '01:00:00', [['02:45', '03:00']], 165, 180],
                ['2026-03-29', '00:30:00', '01:30:00', [['01:30', '03:30']], 90, 210],
                ['2026-11-19', '07:00:00', '09:00:00', [['08:00', '10:00']], 480, 600],
                ['2026-11-19', '07:00:10', '07:00:50', [['08:00', '08:00']], 480, 480],
            ]
            as [$date, $from, $until, $expected, $first, $last]
        ) {
            $this->database->delete('creneau_cours', ['calendrier_id' => $calendar]);
            $this->database->insert('creneau_cours', [
                'calendrier_id' => $calendar,
                'uid_ical' => 'clock',
                'identifiant_occurrence' => 'once',
                'date_locale' => $date,
                'debut_utc' => $date . ' ' . $from,
                'fin_utc' => $date . ' ' . $until,
            ]);
            $presence = $this->rides->presence($date, $teacher)[$teacher];
            self::assertSame(
                $expected,
                array_map(static fn(array $block): array => [$block['start'], $block['end']], $presence['blocks']),
            );
            self::assertSame($first, $presence['first']);
            self::assertSame($last, $presence['last']);
            foreach ($presence['blocks'] as $block) {
                self::assertGreaterThanOrEqual(0, $block['start_minute']);
                self::assertGreaterThanOrEqual($block['start_minute'], $block['end_minute']);
                self::assertLessThanOrEqual(1440, $block['end_minute']);
            }
            self::assertSame(
                $date . ' ' . $until,
                $this->database->fetchOne('SELECT fin_utc FROM creneau_cours WHERE calendrier_id = ?', [$calendar]),
            );
        }
    }

    public function testWarningsUseActualCourseInstantsAcrossClockRollback(): void
    {
        $this->date = '2026-10-25';
        $viewer = $this->teacher();
        $driver = $this->teacher();
        $now = new \DateTimeImmutable('2026-10-24T21:00:00Z');
        $this->rideBrowser($viewer, $now);
        foreach ([$viewer, $driver] as $id) {
            $this->database->delete('creneau_cours', ['uid_ical' => 'fixture-' . $id . '-1']);
            $this->database->update(
                'creneau_cours',
                [
                    'debut_utc' => '2026-10-25 00:45:00',
                    'fin_utc' => '2026-10-25 01:15:00',
                ],
                ['uid_ical' => 'fixture-' . $id . '-0'],
            );
        }
        $this->rides->propose($driver, $this->date, 'aller', '01:55', 2);
        $this->rides->propose($driver, $this->date, 'retour', '02:15', 2);
        $offers = $this->rides->offers($this->date, $viewer);
        self::assertSame([100, 100], array_column($offers, 'score'));
        self::assertSame([true, true], array_column($offers, 'recommended'));
        $week = $this->rides->week($this->date, $this->date, $viewer, $now);
        self::assertSame([false, false], array_column($week['offers'][$this->date], 'conflict'));
    }

    public function testJoinedPresenceRowsReplaceRecommendationsWithoutChangingTheTimeline(): void
    {
        $twig = $this->kernel->getContainer()->get('test.service_container')->get('twig');
        foreach (
            [
                [['aller'], ['retour'], false],
                [['retour'], ['aller'], false],
                [['aller', 'retour'], [], false],
                [[], ['aller'], true],
                [[], ['retour'], true],
                [[], ['aller', 'retour'], true],
                [[], [], false],
            ]
            as [$joined, $recommended, $showRecommendation]
        ) {
            $html = $twig->render('calendar/_presence.html.twig', [
                'teacher' => [
                    'id' => 1,
                    'name' => 'Camille Test',
                    'has_avatar' => false,
                    'first_label' => '08 h 00',
                    'last_label' => '17 h 00',
                    'track_left' => 0,
                    'track_width' => 100,
                    'delays' => [],
                    'blocks' => [],
                    'comparison' => [
                        'morning_score' => 100,
                        'evening_score' => 65,
                        'morning_gap' => 0,
                        'evening_gap' => 30,
                    ],
                    'joined_directions' => $joined,
                    'recommended_directions' => $recommended,
                ],
                'own' => false,
                'day' => [
                    'date' => '2099-01-01',
                    'axisFirst' => '8 h',
                    'axisMiddle' => '12 h 30',
                    'axisLast' => '17 h',
                ],
                'today' => '2099-01-02',
            ]);
            self::assertStringNotContainsString('presence-highlight-', $html);
            self::assertSame($showRecommendation, str_contains($html, 'recommended-presence'));
            self::assertSame($showRecommendation, str_contains($html, 'presence-recommendation'));
            self::assertSame($joined !== [], str_contains($html, 'presence-crew'));
            self::assertStringNotContainsString('presence-status-placeholder', $html);
            self::assertStringContainsString('presence-comparison', $html);
            self::assertStringContainsString('presence-track', $html);
            $expectedScore = match ($showRecommendation ? $recommended : []) {
                ['aller'] => 100,
                ['retour'] => 65,
                default => 83,
            };
            self::assertStringContainsString($expectedScore . ' % compatible', $html);
        }
    }

    public function testPresenceKeepsEachCourseBlockAndComputesDirectionScores(): void
    {
        $teacher = $this->teacher();
        $peer = $this->teacher();
        $people = $this->rides->presence($this->date, $teacher);
        self::assertArrayHasKey($teacher, $people);
        self::assertArrayHasKey($peer, $people);
        self::assertCount(2, $people[$teacher]['blocks']);
        self::assertSame('08:00', $people[$teacher]['blocks'][0]['start']);
        self::assertSame('12:00', $people[$teacher]['blocks'][0]['end']);
        self::assertSame('14:00', $people[$teacher]['blocks'][1]['start']);
        self::assertSame(100, $people[$peer]['comparison']['morning_score']);
        self::assertSame(0, $people[$peer]['comparison']['evening_gap']);
    }

    public function testOffersRankByDirectionAndStopRecommendingAnAlreadyBookedDirection(): void
    {
        $viewer = $this->teacher();
        $best = $this->teacher();
        $other = $this->teacher();
        $this->database->executeStatement(
            "UPDATE creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id
             SET c.debut_utc = DATE_ADD(c.debut_utc, INTERVAL 1 HOUR)
             WHERE a.utilisateur_id = ? AND c.uid_ical = ?",
            [$other, 'fixture-' . $other . '-0'],
        );
        $lessCompatible = $this->rides->propose($other, $this->date, 'aller', '07:00', 2);
        $mostCompatible = $this->rides->propose($best, $this->date, 'aller', '07:15', 2);
        $return = $this->rides->propose($other, $this->date, 'retour', '17:00', 2);
        $offers = $this->rides->offers($this->date, $viewer);
        self::assertSame([$mostCompatible, $return, $lessCompatible], array_map('intval', array_column($offers, 'id')));
        self::assertSame([100, 100, 85], array_column($offers, 'score'));
        self::assertSame([true, true, false], array_column($offers, 'recommended'));
        $this->rides->changeReservation($viewer, $mostCompatible, true);
        $offers = $this->rides->offers($this->date, $viewer);
        self::assertFalse($offers[0]['recommended']);
        self::assertFalse($offers[2]['recommended']);
        $this->rides->propose($best, $this->date, 'retour', '16:30', 2);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($viewer));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertSame(1, $page->filter('.ride.in-crew')->count());
        self::assertStringContainsString('Votre covoiturage · Aller', $page->filter('.ride.in-crew')->text());
        self::assertStringContainsString('Votre conducteur · Aller', $page->filter('.presence-crew')->text());
        self::assertStringContainsString('Trajet recommandé · Retour', $page->filter('.recommended-ride')->text());
        self::assertCount(0, $page->filter('.presence-row.in-crew .presence-recommendation'));
        self::assertCount(0, $page->filter('.presence-row.in-crew.recommended-presence'));
    }

    public function testViewerTolerancesChangePresenceAndOfferOrderWithoutBlockingZeroScores(): void
    {
        $viewer = $this->teacher();
        $morningPeer = $this->teacher();
        $eveningPeer = $this->teacher();
        $this->database->executeStatement(
            'UPDATE creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id SET c.debut_utc = DATE_ADD(c.debut_utc, INTERVAL 30 MINUTE) WHERE a.utilisateur_id = ? AND c.uid_ical = ?',
            [$morningPeer, 'fixture-' . $morningPeer . '-0'],
        );
        $this->database->executeStatement(
            'UPDATE creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id SET c.fin_utc = DATE_ADD(c.fin_utc, INTERVAL 30 MINUTE) WHERE a.utilisateur_id = ? AND c.uid_ical = ?',
            [$eveningPeer, 'fixture-' . $eveningPeer . '-1'],
        );
        $morningOffer = $this->rides->propose($morningPeer, $this->date, 'aller', '07:15', 2);
        $eveningOffer = $this->rides->propose($eveningPeer, $this->date, 'retour', '17:00', 2);
        $this->database->update(
            'utilisateur',
            ['attente_max_aller' => 30, 'attente_max_retour' => 120],
            ['id' => $viewer],
        );
        $presence = $this->rides->presence($this->date, $viewer);
        self::assertSame([$viewer, $eveningPeer, $morningPeer], array_keys($presence));
        self::assertSame(0, $presence[$morningPeer]['comparison']['morning_score']);
        self::assertSame(85, $presence[$eveningPeer]['comparison']['evening_score']);
        self::assertSame(30, $presence[$morningPeer]['comparison']['morning_gap']);
        self::assertSame(30, $presence[$eveningPeer]['comparison']['evening_gap']);
        $offers = $this->rides->offers($this->date, $viewer, $presence);
        self::assertSame([$eveningOffer, $morningOffer], array_map('intval', array_column($offers, 'id')));
        self::assertSame([85, 0], array_column($offers, 'score'));
        self::assertSame([true, false], array_column($offers, 'recommended'));
        $this->database->update(
            'utilisateur',
            ['attente_max_aller' => 120, 'attente_max_retour' => 30],
            ['id' => $viewer],
        );
        $presence = $this->rides->presence($this->date, $viewer);
        self::assertSame([$viewer, $morningPeer, $eveningPeer], array_keys($presence));
        $offers = $this->rides->offers($this->date, $viewer);
        self::assertSame([$morningOffer, $eveningOffer], array_map('intval', array_column($offers, 'id')));
        self::assertSame([85, 0], array_column($offers, 'score'));
        self::assertSame([true, false], array_column($offers, 'recommended'));
        self::assertSame(95, $this->rides->presence($this->date, $morningPeer)[$viewer]['comparison']['morning_score']);
        self::assertSame(95, $this->rides->presence($this->date, $eveningPeer)[$viewer]['comparison']['evening_score']);
        self::assertTrue($this->rides->changeReservation($viewer, $eveningOffer, true));
        self::assertSame(
            1,
            (int) $this->database->fetchOne(
                "SELECT COUNT(*) FROM reservation WHERE trajet_id = ? AND passager_id = ? AND statut = 'active'",
                [$eveningOffer, $viewer],
            ),
        );
    }

    public function testEqualScoresUseDeterministicPresenceAndOfferTies(): void
    {
        $viewer = $this->teacher();
        $first = $this->teacher();
        $second = $this->teacher();
        foreach ([$first => 15, $second => -15] as $id => $minutes) {
            $this->database->executeStatement(
                'UPDATE creneau_cours c JOIN calendrier_ade a ON a.id = c.calendrier_id SET c.debut_utc = TIMESTAMPADD(MINUTE, ?, c.debut_utc) WHERE a.utilisateur_id = ? AND c.uid_ical = ?',
                [$minutes, $id, 'fixture-' . $id . '-0'],
            );
        }
        $secondTrip = $this->rides->propose($second, $this->date, 'aller', '07:15', 2);
        $firstTrip = $this->rides->propose($first, $this->date, 'aller', '07:15', 2);
        self::assertSame([$viewer, $first, $second], array_keys($this->rides->presence($this->date, $viewer)));
        $offers = $this->rides->offers($this->date, $viewer);
        self::assertSame([$secondTrip, $firstTrip], array_map('intval', array_column($offers, 'id')));
        self::assertSame([98, 98], array_column($offers, 'score'));
        self::assertSame([true, false], array_column($offers, 'recommended'));
        self::assertSame($offers, $this->rides->offers($this->date, $viewer));
    }

    public function testScheduleWarningsPreserveScoreAndReservationInBothViews(): void
    {
        $viewer = $this->teacher();
        $driver = $this->teacher();
        $other = $this->teacher();
        $late = $this->rides->propose($driver, $this->date, 'aller', '08:00', 2);
        $early = $this->rides->propose($driver, $this->date, 'retour', '15:59', 2);
        $exact = $this->rides->propose($other, $this->date, 'retour', '16:00', 2);
        $midnight = $this->rides->propose($this->teacher(), $this->date, 'aller', '23:50', 2);
        $offers = array_column($this->rides->offers($this->date, $viewer), null, 'id');
        foreach ([$late, $early, $midnight] as $id) {
            self::assertSame(100, $offers[$id]['score']);
            self::assertTrue($offers[$id]['conflict']);
            self::assertFalse($offers[$id]['recommended']);
            self::assertTrue($offers[$id]['can_join']);
        }
        self::assertTrue($offers[$exact]['recommended']);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($viewer));
        foreach (['jour', 'planning'] as $mode) {
            $page = $browser->request('GET', '/calendrier?vue=' . $mode . '&date=' . $this->date);
            self::assertCount(3, $page->filter('.schedule-warning'));
            self::assertStringContainsString('Risque de retard', $page->text());
            self::assertStringContainsString('fin de votre dernier cours', $page->text());
        }
        $arrival = $this->rides->propose($other, $this->date, 'aller', '07:25', 2);
        self::assertTrue(array_column($this->rides->offers($this->date, $viewer), null, 'id')[$arrival]['recommended']);
        self::assertTrue($this->rides->changeReservation($viewer, $late, true));
    }

    public function testNoAdeMeansNoComparisonOrRecommendation(): void
    {
        $driver = $this->teacher();
        $absent = $this->teacher(false);
        $this->rides->propose($driver, $this->date, 'aller', '07:15', 1);
        $presence = $this->rides->presence($this->date, $absent);
        self::assertNull($presence[$driver]['comparison']);
        $offers = $this->rides->offers($this->date, $absent);
        self::assertCount(1, $offers);
        self::assertFalse($offers[0]['conflict']);
        self::assertNull($offers[0]['comparison']);
        self::assertSame(-1, $offers[0]['score']);
        self::assertFalse($offers[0]['recommended']);
    }
}

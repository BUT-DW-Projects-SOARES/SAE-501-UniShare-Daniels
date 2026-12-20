<?php

namespace App\Tests\Functional\Covoiturage;

trait RideStatisticsVolumeTrait
{
    public function testGlobalStatisticsTransferOnlyOneRowPerPopulatedMonth(): void
    {
        $driver = $this->teacher();
        $passenger = $this->teacher();
        $stats = new \App\Service\Covoiturage\RideStatistics($this->database);
        $month = new \DateTimeImmutable('2018-06-01');
        // MariaDB compte les lignes envoyées sur cette connexion, hors SHOW STATUS.
        $sent = fn() => (int) $this->database->fetchAssociative("SHOW SESSION STATUS LIKE 'Rows_sent'")['Value'];
        for ($day = 1; $day <= 20; ++$day) {
            $this->database->insert('trajet', [
                'conducteur_id' => $driver,
                'date_locale' => sprintf('2018-06-%02d', $day),
                'sens' => 'aller',
                'heure_depart' => '08:00:00',
                'capacite' => 1,
                'statut' => 'ouvert',
            ]);
            $this->database->insert('reservation', [
                'trajet_id' => $this->database->lastInsertId(),
                'passager_id' => $passenger,
                'statut' => 'active',
                'reserve_le' => '2018-05-01 10:00:00',
            ]);
            if ($day === 1 || $day === 20) {
                $before = $sent();
                $report = $stats->report($month, new \DateTimeImmutable('2019-01-01'), $driver, false);
                self::assertSame(1, $sent() - $before);
                self::assertSame($day, $report['generalYear']['rides']);
            }
        }
    }

    public function testAnnualGlobalStatisticsKeepTwelveRowsForTwelveHundredTrips(): void
    {
        $drivers = [$this->teacher(false), $this->teacher(false), $this->teacher(false), $this->teacher(false)];
        $passengers = array_map(fn() => $this->teacher(false), range(1, 6));
        $stats = new \App\Service\Covoiturage\RideStatistics($this->database);
        $sent = fn() => (int) $this->database->fetchAssociative("SHOW SESSION STATUS LIKE 'Rows_sent'")['Value'];

        for ($day = 1; $day <= 25; ++$day) {
            for ($month = 1; $month <= 12; ++$month) {
                foreach ($drivers as $index => $driver) {
                    $this->database->insert('trajet', [
                        'conducteur_id' => $driver,
                        'date_locale' => sprintf('2017-%02d-%02d', $month, $day),
                        'sens' => 'aller',
                        'heure_depart' => '08:00:00',
                        'capacite' => 2,
                        'statut' => 'ouvert',
                    ]);
                    $id = $this->database->lastInsertId();
                    // Deux voitures sur quatre transportent un second passager.
                    foreach ([$index, $index + 4] as $seat) {
                        if (isset($passengers[$seat])) {
                            $this->database->insert('reservation', [
                                'trajet_id' => $id,
                                'passager_id' => $passengers[$seat],
                                'statut' => 'active',
                                'reserve_le' => '2016-12-01 10:00:00',
                            ]);
                        }
                    }
                }
            }
            if ($day === 1 || $day === 25) {
                $before = $sent();
                $report = $stats->report(
                    new \DateTimeImmutable('2017-06-01'),
                    new \DateTimeImmutable('2018-01-01'),
                    $drivers[0],
                    false,
                );
                self::assertSame(12, $sent() - $before);
                self::assertSame([], $report['history']);
                self::assertSame(array_fill(0, 12, 4 * $day), $report['generalSeries']);
                self::assertSame(array_fill(0, 12, $day), $report['personalSeries']);
                foreach (['Month' => $day, 'Year' => 12 * $day] as $period => $days) {
                    self::assertSame(
                        ['rides' => 4 * $days, 'days' => $days, 'occupants' => 10 * $days, 'averageOccupants' => 2.5],
                        $report['general' . $period],
                    );
                    self::assertSame(3 * $days, $report['personal' . $period]['occupants']);
                }
            }
        }
    }
}

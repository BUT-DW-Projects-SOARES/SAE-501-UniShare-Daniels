<?php

namespace App\Tests\Functional\Account;

trait AccountAdeTrait
{
    public function testAccountDisplaysTheLatestAdeAttemptForAnExistingCalendar(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = $this->account();
        $this->database->insert('calendrier_ade', [
            'utilisateur_id' => $user->getId(),
            'url_ical_chiffree' => '',
            'statut_sync' => 'reussi',
            'derniere_reussite_le' => '2026-11-17 12:00:00',
            'derniere_tentative_le' => '2026-11-18 08:45:00',
        ]);
        $client->loginUser($user);
        self::getContainer()->get('twig')->enableStrictVariables();
        $page = $client->request('GET', '/compte');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Dernière tentative', $page->filter('#account')->text());
        self::assertStringContainsString('18/11/2026 à 09:45', $page->filter('#account')->text());
        self::assertStringContainsString('17/11/2026 à 13:00', $page->filter('#account')->text());
    }

    public function testAdeRejectsAnInvalidResourceNumberAndShowsTheError(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $user = $this->account();
        $client->loginUser($user);
        $page = $client->request('GET', '/compte');
        $client->submit(
            $page->selectButton('Enregistrer et synchroniser le calendrier')->form([
                'calendar_resource' => 'https://adecons.unistra.fr/',
            ]),
        );
        self::assertResponseRedirects('/compte', 303);
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Saisissez l’ID utilisateur ADE');
    }

    public function testRemovingPlanningDeletesOnlyItsOwnersImportedData(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $owner = $this->account();
        $other = $this->account();
        $calendars = [];
        foreach ([$owner, $other] as $user) {
            $this->database->insert('calendrier_ade', [
                'utilisateur_id' => $user->getId(),
                'url_ical_chiffree' => '',
                'statut_sync' => 'reussi',
            ]);
            $calendar = (int) $this->database->lastInsertId();
            $calendars[] = $calendar;
            $this->database->insert('creneau_cours', [
                'calendrier_id' => $calendar,
                'uid_ical' => 'test',
                'identifiant_occurrence' => 'test',
                'date_locale' => '2026-11-17',
                'debut_utc' => '2026-11-17 08:00:00',
                'fin_utc' => '2026-11-17 09:00:00',
            ]);
        }
        $client->loginUser($owner);
        $client->request('POST', '/compte/modifier/supprimer-calendrier', ['_csrf_token' => 'incorrect']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(
            2,
            (int) $this->database->fetchOne('SELECT COUNT(*) FROM calendrier_ade WHERE id IN (?, ?)', $calendars),
        );
        $page = $client->request('GET', '/compte');
        self::assertCount(
            1,
            $page->filter(
                '.account-card-actions > .account-calendar-delete + button[form="account-calendar-form"].primary',
            ),
        );
        $client->submit($page->selectButton('Supprimer mon planning')->form());
        self::assertResponseRedirects('/compte', 303);
        self::assertFalse($this->database->fetchOne('SELECT id FROM calendrier_ade WHERE id = ?', [$calendars[0]]));
        self::assertSame(
            0,
            (int) $this->database->fetchOne('SELECT COUNT(*) FROM creneau_cours WHERE calendrier_id = ?', [
                $calendars[0],
            ]),
        );
        self::assertSame(
            1,
            (int) $this->database->fetchOne('SELECT COUNT(*) FROM creneau_cours WHERE calendrier_id = ?', [
                $calendars[1],
            ]),
        );
        $client->followRedirect();
        self::assertSelectorNotExists('.account-calendar-delete');
        self::assertSelectorTextContains('.toast-success', 'Votre planning et son lien ADE ont été supprimés.');
    }
}

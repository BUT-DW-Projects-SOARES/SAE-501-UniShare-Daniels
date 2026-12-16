<?php

namespace App\Tests\Functional\Covoiturage;

use App\Service\Notification\NotificationService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

trait RideInvitationsTrait
{
    public function testPassengerCanInviteWithinRemainingCapacityOnBothLegs(): void
    {
        $passenger = $this->teacher(false);
        $driver = $this->teacher();
        $guest = $this->teacher();
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($passenger));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertCount(1, $page->filter('#proposal-invitees input[value="' . $guest . '"]'));
        $form = $page
            ->selectButton('Enregistrer le covoiturage')
            ->form(['role' => 'passenger', 'direction' => 'aller_retour']);
        $data = ['driver_id' => $driver, 'note' => ' Près du quai '] + $form->getPhpValues();
        $legacy = $data;
        unset($legacy['recipient']);
        $browser->request('POST', $form->getUri(), $legacy);
        self::assertSame([], $this->rides->myRides($driver));
        $browser->request('POST', $form->getUri(), ['note' => str_repeat('é', 301)] + $data);
        self::assertSame([], $this->rides->myRides($driver));
        foreach ([[1, $guest], [9, $guest], [2, $driver], [2, $passenger]] as [$capacity, $invalid]) {
            $browser->request('POST', $form->getUri(), ['capacity' => $capacity, 'invitees' => [$invalid]] + $data);
            self::assertSame(303, $browser->getResponse()->getStatusCode());
            self::assertSame([], $this->rides->myRides($driver));
        }
        $browser->request('POST', $form->getUri(), ['capacity' => 2, 'invitees' => [$guest]] + $data);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertCount(2, $this->rides->myRides($passenger));
        foreach ($this->rides->myRides($driver) as $trip) {
            self::assertSame('Près du quai', $trip['note']);
            self::assertSame($passenger, (int) $trip['auteur_note_id']);
            self::assertSame(0, (int) $trip['available']);
            self::assertCount(1, $trip['passengers']);
            self::assertCount(1, $trip['invitees']);
        }
        foreach ([$guest => 'trajet_invitation', $driver => 'trajet_conducteur'] as $recipient => $type) {
            $messages = $this->database->fetchFirstColumn(
                'SELECT contenu FROM notification WHERE utilisateur_id = ? AND acteur_id = ? AND type = ? ORDER BY id',
                [$recipient, $passenger, $type],
            );
            self::assertCount(2, $messages);
            self::assertStringContainsString('aller du ', $messages[0]);
            self::assertStringContainsString('retour du ', $messages[1]);
        }
    }

    public function testInvitationsHoldSeatsAndNotifyTheDriverOfBothResponses(): void
    {
        $driver = $this->teacher();
        $accepts = $this->teacher();
        $declines = $this->teacher();
        $other = $this->teacher(false);
        $notifications = $this->kernel->getContainer()->get('test.service_container')->get(NotificationService::class);
        $notifications->savePreferences($accepts, false, true, false);

        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($this->securityUser($driver));
        $page = $browser->request('GET', '/calendrier?date=' . $this->date);
        self::assertCount(1, $page->filter(sprintf('#proposal-invitees input[value="%d"]', $accepts)));
        self::assertCount(0, $page->filter(sprintf('#proposal-invitees input[value="%d"]', $other)));
        $form = $page->selectButton('Enregistrer le covoiturage')->form([
            'role' => 'driver',
            'direction' => 'aller',
            'departure' => '07:15',
            'capacity' => '2',
        ]);
        $browser->request('POST', '/trajets/proposer', [...$form->getPhpValues(), 'invitees' => [$accepts, $declines]]);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        $trip = $this->rides->myRides($driver)[0];
        $tripId = (int) $trip['id'];
        self::assertSame(0, (int) $trip['available']);
        self::assertSame([], $trip['passengers']);
        self::assertCount(2, $trip['invitees']);
        self::assertSame([], $notifications->listForUser($accepts));
        self::assertSame(
            1,
            (int) $this->database->fetchOne(
                "SELECT COUNT(*) FROM ride_mail_outbox m JOIN notification n ON n.id = m.notification_id
             WHERE n.utilisateur_id = ? AND n.type = 'trajet_invitation'",
                [$accepts],
            ),
        );
        self::assertFalse($this->rides->changeReservation($other, $tripId, true, invitation: true));
        try {
            $this->rides->changeReservation($other, $tripId, true);
            self::fail('Une invitation doit bloquer une place.');
        } catch (\DomainException $error) {
            self::assertSame('Toutes les places sont réservées.', $error->getMessage());
        }

        $browser->loginUser($this->securityUser($accepts));
        $page = $browser->request('GET', '/trajets');
        $browser->request('POST', "/trajets/$tripId/accepter", ['_csrf_token' => 'invalid']);
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        $browser->submit(
            $page
                ->filter('#invitations')
                ->selectButton('Accepter')
                ->form(['comment' => 'Sac bleu']),
        );
        self::assertStringContainsString('Sac bleu', $notifications->listForUser($driver)[0]['contenu']);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertFalse($this->rides->changeReservation($accepts, $tripId, true, invitation: true));
        self::assertSame(
            [$accepts],
            array_map('intval', array_column($this->rides->myRides($driver)[0]['passengers'], 'id')),
        );

        $browser->loginUser($this->securityUser($declines));
        $page = $browser->request('GET', '/notifications');
        self::assertSame('/trajets#invitations', $page->selectLink('Voir mes invitations')->attr('href'));
        $page = $browser->request('GET', '/trajets');
        $browser->submit($page->filter('#invitations')->selectButton('Refuser')->form());
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame([], $this->rides->myRides($declines));
        self::assertSame(1, (int) $this->rides->myRides($driver)[0]['available']);
        self::assertEqualsCanonicalizing(
            ['trajet_invitation_acceptee', 'trajet_invitation_refusee'],
            array_column($notifications->listForUser($driver), 'type'),
        );
        self::assertTrue($this->rides->changeReservation($other, $tripId, true));
    }

    public function testRoundTripInvitationsRequireCapacityAndRemainIndependent(): void
    {
        $driver = $this->teacher();
        $invitee = $this->teacher();
        $other = $this->teacher();
        try {
            $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 1, [$invitee, $other]);
            self::fail('La capacité doit être vérifiée avant la publication.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('chaque personne invitée', $error->getMessage());
        }
        self::assertSame([], $this->rides->myRides($driver));

        $pair = $this->rides->proposeRoundTrip($driver, $this->date, '07:15', '17:15', 1, [$invitee]);
        self::assertTrue($this->rides->changeReservation($invitee, $pair['aller'], true, invitation: true));
        self::assertTrue($this->rides->cancel($driver, $pair['retour']));
        self::assertSame(
            'active',
            $this->database->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ?', [$pair['aller']]),
        );
        self::assertSame(
            'annulee',
            $this->database->fetchOne('SELECT statut FROM reservation WHERE trajet_id = ?', [$pair['retour']]),
        );
    }
}

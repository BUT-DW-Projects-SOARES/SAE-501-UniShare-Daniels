<?php

namespace App\Tests\Functional\Security;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Email;

final class RegistrationTest extends WebTestCase
{
    private Connection $connection;
    private string $email;

    public function testRegistrationLinksToTheOpenAdeGuide(): void
    {
        $client = self::createClient();
        $login = $client->request('GET', '/connexion');
        self::assertResponseIsSuccessful();
        $links = $login->filter('.auth-links a.link-button.outline');
        self::assertSame(
            ['/mot-de-passe-oublie', '/inscription', '/attente-validation'],
            $links->each(static fn($link): string => $link->attr('href')),
        );
        foreach ($links as $link) {
            $client->request('GET', $link->getAttribute('href'));
            self::assertResponseIsSuccessful();
        }

        $page = $client->request('GET', '/inscription');
        self::assertResponseIsSuccessful();
        $link = $page->filter('.registration-ade-heading a');
        self::assertCount(1, $link);
        self::assertSame('_blank', $link->attr('target'));
        self::assertSame('/aide?rubrique=ade#guide-ade', $link->attr('href'));
        $client->click($link->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#guide-ade[open]', 'resources=');

        $client->request('GET', '/aide');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#guide-ade:not([open])');
        self::assertSelectorNotExists('#help details[open]');
        $page = $client->getCrawler();
        $legal = $page->filter('#help a[href="/mentions-legales#donnees-personnelles"]');
        self::assertCount(1, $legal);
        self::assertSame('Mentions légales', $legal->text());
        $client->click($legal->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#donnees-personnelles');
    }

    public function testAnEnrolleeConfirmsTheirAddressBeforeTheAdminCanApprove(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $database = self::getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $database->fetchOne('SELECT DATABASE()'));
        $this->connection = $database;
        $this->email = 'inscription-' . bin2hex(random_bytes(8)) . '@example.invalid';
        $messages = [];
        self::getContainer()
            ->get('event_dispatcher')
            ->addListener(MessageEvent::class, static function (MessageEvent $event) use (&$messages): void {
                $messages[] = $event->getMessage();
            });

        $fields = [
            'first_name' => 'Camille',
            'last_name' => 'Test',
            'email' => $this->email,
            'ade_identifier' => 'HAG-4321',
        ];
        $page = $client->request('GET', '/inscription');
        self::assertSelectorNotExists('input[type="password"]');
        $client->submit($page->selectButton('Créer mon compte')->form($fields));
        self::assertResponseRedirects('/attente-validation', 303);
        self::assertCount(1, $messages);
        $mail = $messages[0];
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame($this->email, $mail->getTo()[0]->getAddress());
        self::assertSame(1, preg_match('~/validation/([a-f0-9]{64})~', $mail->getTextBody(), $match));

        $tokenRow = $database->fetchAssociative(
            'SELECT u.id, u.role, u.ade_identifiant, u.email_verifie_le, u.approuve_le, t.jeton_hash
             FROM utilisateur u JOIN jeton_compte t ON t.utilisateur_id = u.id WHERE u.email = ?',
            [$this->email],
        );
        self::assertSame('ROLE_ENSEIGNANT', $tokenRow['role']);
        self::assertSame('HAG-4321', $tokenRow['ade_identifiant']);
        self::assertNull($tokenRow['email_verifie_le']);
        self::assertNull($tokenRow['approuve_le']);
        self::assertSame(hash('sha256', $match[1]), $tokenRow['jeton_hash']);

        $page = $client->request('GET', '/attente-validation');
        $client->submit($page->selectButton('Renvoyer le lien de confirmation')->form(['email' => $this->email]));
        self::assertResponseRedirects('/attente-validation', 303);
        self::assertCount(2, $messages);
        self::assertNotSame($mail->getTextBody(), $messages[1]->getTextBody());
        self::assertSame(1, preg_match('~/validation/([a-f0-9]{64})~', $messages[1]->getTextBody(), $match));
        $client->submit(
            $client
                ->request('GET', '/attente-validation')
                ->selectButton('Renvoyer le lien de confirmation')
                ->form(['email' => $this->email]),
        );
        self::assertCount(2, $messages);

        $page = $client->request('GET', $match[0]);
        self::assertCount(1, $page->filter('input[type="password"]'));
        self::assertSelectorExists('button[aria-controls="verification-password"]');
        self::assertNull(
            $database->fetchOne('SELECT email_verifie_le FROM utilisateur WHERE id = ?', [$tokenRow['id']]),
        );
        $client->submit($page->selectButton('Confirmer mon adresse e-mail')->form(['password' => 'court']));
        self::assertNull(
            $database->fetchOne('SELECT email_verifie_le FROM utilisateur WHERE id = ?', [$tokenRow['id']]),
        );

        $page = $client->request('GET', $match[0]);
        $client->submit(
            $page->selectButton('Confirmer mon adresse e-mail')->form([
                'password' => 'nouveau-mot-de-passe-456',
            ]),
        );
        self::assertResponseIsSuccessful();
        $user = $database->fetchAssociative(
            'SELECT email_verifie_le, approuve_le, mot_de_passe_hash FROM utilisateur WHERE id = ?',
            [$tokenRow['id']],
        );
        self::assertTrue(password_verify('nouveau-mot-de-passe-456', $user['mot_de_passe_hash']));
        self::assertNotNull($user['email_verifie_le']);
        self::assertNull($user['approuve_le']);

        $page = $client->request('GET', $match[0]);
        $client->submit(
            $page->selectButton('Confirmer mon adresse e-mail')->form([
                'password' => 'nouveau-mot-de-passe-456',
            ]),
        );
        self::assertSelectorTextContains('[role="alert"]', 'La confirmation a échoué');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection, $this->email)) {
            $this->connection->delete('utilisateur', ['email' => $this->email]);
        }

        parent::tearDown();
    }
}

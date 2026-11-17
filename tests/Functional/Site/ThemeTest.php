<?php

namespace App\Tests\Functional\Site;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ThemeTest extends WebTestCase
{
    public function testAnonymousThemeIsRenderedOnTheBodyAndCanBeChangedWithoutReload(): void
    {
        $client = self::createClient();
        $page = $client->request('GET', '/connexion');
        self::assertSelectorExists('body[data-theme="clair"]');
        $form = $page->filter('.desktop-nav .theme-form')->form();
        $client->submit($form);
        self::assertResponseRedirects('/connexion', 303);
        $client->followRedirect();
        self::assertSelectorExists('body[data-theme="sombre"]');

        $client->request('POST', '/theme', ['theme' => 'clair', 'target' => '/connexion', '_csrf_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testSignedInThemeIsPersistedPerAccountAndRedirectIsLocal(): void
    {
        $client = self::createClient();
        $db = self::getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $db->fetchOne('SELECT DATABASE()'));
        $email = bin2hex(random_bytes(8)) . '@example.invalid';
        $db->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Camille',
            'nom' => 'Test',
            'mot_de_passe_hash' => password_hash('theme-test-password', PASSWORD_DEFAULT),
            'role' => 'ROLE_ENSEIGNANT',
            'email_verifie_le' => gmdate('Y-m-d H:i:s'),
            'approuve_le' => gmdate('Y-m-d H:i:s'),
            'cree_le' => gmdate('Y-m-d H:i:s'),
        ]);
        try {
            $page = $client->request('GET', '/connexion');
            $client->submit(
                $page->filter('#login-form')->form(['email' => $email, 'password' => 'theme-test-password']),
            );
            $page = $client->request('GET', '/compte');
            $client->submit($page->filter('.desktop-nav .theme-form')->form(['target' => '//example.invalid']));
            self::assertResponseRedirects('/', 303);
            self::assertSame(
                'sombre',
                $db->fetchOne('SELECT theme_preference FROM utilisateur WHERE email = ?', [$email]),
            );
            $client->followRedirect();
            self::assertSelectorExists('body[data-theme="sombre"]');
            self::assertSelectorExists('.main-menu .theme-form');
            self::assertSelectorNotExists('.mobile-toolbar .theme-form');
        } finally {
            $db->delete('utilisateur', ['email' => $email]);
        }
    }
}

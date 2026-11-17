<?php

namespace App\Tests\Functional\Security;

use App\Kernel;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class LoginTest extends WebTestCase
{
    private KernelBrowser $browser;
    private Connection $database;
    private array $emails = [];

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $kernel = new Kernel('test', false);
        $kernel->boot();
        $this->database = $kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $this->database->fetchOne('SELECT DATABASE()'));
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            foreach ($this->emails as $email) {
                $this->database->delete('utilisateur', ['email' => $email]);
            }
            $this->database->close();
        }
        parent::tearDown();
    }

    public function testTeacherLogsInAndCannotAccessAdmin(): void
    {
        $email = $this->createUser('ROLE_ENSEIGNANT');

        $this->browser->request('GET', '/compte');
        self::assertResponseRedirects('/connexion');
        $this->signIn($email);
        self::assertResponseRedirects('/compte');
        $this->browser->followRedirect();
        self::assertSelectorTextContains('#account', 'Camille Test');
        self::assertSelectorNotExists('a[href="/admin"]');

        $this->browser->request('GET', '/admin');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAdminCanAccessAdminAndLogout(): void
    {
        $email = $this->createUser('ROLE_ADMIN');
        $this->signIn($email);
        $page = $this->browser->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#admin-title', 'Tableau de bord');
        self::assertSelectorExists('nav[aria-label="Menu d’administration"]');

        $this->browser->submit($page->filter('.logout-form')->first()->form());
        self::assertResponseRedirects('/connexion');
        $this->browser->request('GET', '/admin');
        self::assertResponseRedirects('/connexion');
    }

    public function testAccountAwaitingApprovalCannotLogin(): void
    {
        $email = $this->createUser('ROLE_ENSEIGNANT', false);
        $this->signIn($email);
        self::assertResponseRedirects('/connexion');
        $this->browser->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Connexion impossible');
    }

    public function testSuspensionEndsAnOpenSession(): void
    {
        $email = $this->createUser('ROLE_ENSEIGNANT');
        $this->signIn($email);
        self::assertResponseRedirects('/calendrier');

        $this->database->update('utilisateur', ['suspendu_le' => gmdate('Y-m-d H:i:s')], ['email' => $email]);
        $this->browser->request('GET', '/compte');
        self::assertResponseRedirects('/connexion');
    }

    public function testRememberMeSurvivesSessionRemovalAndHonoursSuspension(): void
    {
        $email = $this->createUser('ROLE_ENSEIGNANT');
        $page = $this->browser->request('GET', '/connexion');
        $this->browser->submit(
            $page->filter('#login-form')->form([
                'email' => $email,
                'password' => 'demo-test-connection',
                '_remember_me' => '1',
            ]),
        );
        self::assertResponseRedirects('/calendrier');
        $cookies = $this->browser->getCookieJar()->all();
        self::assertNotEmpty(array_filter($cookies, static fn($cookie) => $cookie->getName() === 'REMEMBERME'));
        foreach ($cookies as $cookie) {
            if ($cookie->getName() !== 'REMEMBERME') {
                $this->browser->getCookieJar()->expire($cookie->getName());
            }
        }
        $this->browser->request('GET', '/compte');
        self::assertResponseIsSuccessful();

        $this->database->update('utilisateur', ['suspendu_le' => gmdate('Y-m-d H:i:s')], ['email' => $email]);
        $this->browser->request('GET', '/compte');
        self::assertResponseRedirects('/connexion');
    }

    private function signIn(string $email): void
    {
        $page = $this->browser->request('GET', '/connexion');
        $this->browser->submit(
            $page->filter('#login-form')->form([
                'email' => $email,
                'password' => 'demo-test-connection',
            ]),
        );
    }

    private function createUser(string $role, bool $approved = true): string
    {
        $email = bin2hex(random_bytes(8)) . '@example.invalid';
        $this->emails[] = $email;
        $now = gmdate('Y-m-d H:i:s');
        $this->database->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Camille',
            'nom' => 'Test',
            'mot_de_passe_hash' => password_hash('demo-test-connection', PASSWORD_DEFAULT),
            'role' => $role,
            'email_verifie_le' => $now,
            'approuve_le' => $approved ? $now : null,
            'cree_le' => $now,
        ]);

        return $email;
    }
}

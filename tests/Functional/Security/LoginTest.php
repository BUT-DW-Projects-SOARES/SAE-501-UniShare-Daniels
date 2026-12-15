<?php

namespace App\Tests\Functional\Security;

use App\Kernel;
use App\Service\Ade\CalendarImport;
use App\Service\Ade\ScheduledCalendarSync;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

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

    public function testLoginRefreshesAnExistingStaleCalendarAfterTheResponse(): void
    {
        $email = $this->createUser('ROLE_ENSEIGNANT');
        $id = (int) $this->database->fetchOne('SELECT id FROM utilisateur WHERE email = ?', [$email]);
        $this->browser->disableReboot();
        $services = self::getContainer();
        $orm = $services->get(OrmStore::class);
        $calls = 0;
        $http = new MockHttpClient(static function () use (&$calls): MockResponse {
            ++$calls;
            return new MockResponse("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Fixture//FR\r\nEND:VCALENDAR\r\n");
        });
        $import = new CalendarImport($orm, 'fixture-key', $http);
        self::assertSame(0, $import->sync($id, 'https://adecons.unistra.fr/export?resources=8143&projectId=7'));
        self::assertSame('8143', $import->resourceNumber($id, null));
        self::assertStringContainsString('resources=8143', $import->link($id));
        $this->database->update(
            'calendrier_ade',
            ['derniere_tentative_le' => '2020-01-01 00:00:00'],
            ['utilisateur_id' => $id],
        );
        $services->set(ScheduledCalendarSync::class, new ScheduledCalendarSync($orm, $import));

        $this->signIn($email);
        self::assertResponseRedirects('/calendrier');
        self::assertSame(2, $calls);
        self::assertNotSame(
            '2020-01-01 00:00:00',
            $this->database->fetchOne('SELECT derniere_tentative_le FROM calendrier_ade WHERE utilisateur_id = ?', [
                $id,
            ]),
        );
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

    public function testLoginAndLogoutLeaveOtherApplicationsCookiesUntouched(): void
    {
        $email = $this->createUser('ROLE_ENSEIGNANT');
        $options = self::getContainer()->getParameter('session.storage.options');
        self::assertSame('UNISHARESESSID', $options['name']);
        $jar = $this->browser->getCookieJar();
        $otherCookies = ['PHPSESSID' => 'other-session', 'REMEMBERME' => 'other-persistent'];
        foreach ($otherCookies as $name => $value) {
            $jar->set(new Cookie($name, $value, domain: 'localhost'));
        }

        $this->signIn($email);
        self::assertResponseRedirects('/calendrier');
        $page = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        $this->browser->submit($page->filter('.logout-form')->first()->form());
        self::assertResponseRedirects('/connexion');
        foreach ($otherCookies as $name => $value) {
            self::assertSame($value, $jar->get($name)?->getValue());
        }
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
        $jar = $this->browser->getCookieJar();
        $session = self::getContainer()->get('session.factory')->createSession()->getName();
        self::assertNotNull($jar->get('UNISHARE_REMEMBERME'));
        $jar->expire($session);
        $this->browser->request('GET', '/compte');
        self::assertResponseIsSuccessful();

        $this->database->update('utilisateur', ['suspendu_le' => gmdate('Y-m-d H:i:s')], ['email' => $email]);
        $jar->expire($session);
        self::assertNotNull($jar->get('UNISHARE_REMEMBERME'));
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

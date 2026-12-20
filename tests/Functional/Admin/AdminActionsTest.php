<?php

namespace App\Tests\Functional\Admin;

use App\Kernel;
use App\Security\User;
use App\Service\Admin\AdminData;
use App\Service\Admin\AdminOperationException;
use App\Service\Security\PasswordReset;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class AdminActionsTest extends TestCase
{
    private Kernel $kernel;
    private Connection $connection;
    private array $ids = [];
    private array $tripIds = [];

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $this->connection = $this->kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', (string) $this->connection->fetchOne('SELECT DATABASE()'));
    }

    protected function tearDown(): void
    {
        foreach ($this->tripIds as $tripId) {
            $this->connection->delete('reservation', ['trajet_id' => $tripId]);
            $this->connection->delete('trajet', ['id' => $tripId]);
        }
        foreach ($this->ids as $id) {
            $this->connection->delete('utilisateur', ['id' => $id]);
        }
        $this->kernel->shutdown();
    }

    public function testAdminRoutesKeepTheirNamesMethodsAndPaths(): void
    {
        $routes = $this->kernel->getContainer()->get('router')->getRouteCollection();
        $expected = [
            'unishare_admin' => 'GET /admin',
            'unishare_admin_users' => 'GET /admin/utilisateurs',
            'unishare_admin_user_calendar' => 'GET /admin/utilisateurs/{id}/calendrier',
            'unishare_admin_user_action' => 'POST /admin/utilisateurs/{id}/{action}',
            'unishare_admin_user_reset' => 'POST /admin/utilisateurs/{id}/reinitialiser',
            'unishare_admin_trips' => 'GET /admin/trajets',
            'unishare_admin_trips_clean' => 'POST /admin/trajets/nettoyer',
            'unishare_admin_trips_delete_all' => 'POST /admin/trajets/tout-supprimer',
            'unishare_admin_trip' => 'GET /admin/trajets/{id}',
            'unishare_admin_trip_cancel' => 'POST /admin/trajets/{id}/annuler',
            'unishare_admin_trip_edit' => 'POST /admin/trajets/{id}/modifier',
            'unishare_admin_trip_delete' => 'POST /admin/trajets/{id}/supprimer',
            'unishare_admin_notifications_clean' => 'POST /admin/notifications/nettoyer',
            'unishare_admin_notifications' => 'GET /admin/notifications',
            'unishare_admin_config' => 'GET /admin/configuration',
            'unishare_admin_examples' => 'POST /admin/configuration/exemples',
            'unishare_admin_settings_save' => 'POST /admin/configuration/reglages/{section}',
            'unishare_admin_mail_save' => 'POST /admin/configuration/email',
            'unishare_admin_mail_test' => 'POST /admin/configuration/email/test',
        ];
        foreach ($expected as $name => $contract) {
            $route = $routes->get($name);
            self::assertNotNull($route, $name);
            self::assertSame($contract, implode('|', $route->getMethods()) . ' ' . $route->getPath(), $name);
        }
    }

    public function testApprovalRequiresAdminAndValidCsrf(): void
    {
        $teacher = $this->account('ROLE_ENSEIGNANT', true);
        $admin = $this->account('ROLE_ADMIN', true);
        $target = $this->account('ROLE_ENSEIGNANT', false);
        $path = '/admin/utilisateurs/' . $target->getId() . '/approuver';

        $browser = new KernelBrowser($this->kernel);
        $browser->loginUser($teacher);
        $browser->request('POST', $path, ['_csrf_token' => 'invalide']);
        self::assertSame(403, $browser->getResponse()->getStatusCode());

        $browser->loginUser($admin);
        $browser->request('POST', $path, ['_csrf_token' => 'invalide']);
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        self::assertNull(
            $this->connection->fetchOne('SELECT approuve_le FROM utilisateur WHERE id = ?', [$target->getId()]),
        );

        $search = '/admin/utilisateurs?' . http_build_query(['q' => $target->getUserIdentifier()]);
        $page = $browser->request('GET', $search);
        self::assertSame(200, $browser->getResponse()->getStatusCode());
        $browser->submit($page->selectButton('Approuver')->form());
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertNotNull(
            $this->connection->fetchOne('SELECT approuve_le FROM utilisateur WHERE id = ?', [$target->getId()]),
        );
    }

    public function testTripCancellationAndDeletionUseTheRenderedForms(): void
    {
        $admin = $this->account('ROLE_ADMIN', true);
        $driver = $this->account('ROLE_ENSEIGNANT', true);
        $this->connection->insert('trajet', [
            'conducteur_id' => $driver->getId(),
            'date_locale' => (new \DateTimeImmutable('+7 days'))->format('Y-m-d'),
            'sens' => 'aller',
            'heure_depart' => '07:30:00',
            'capacite' => 2,
            'statut' => 'ouvert',
        ]);
        $id = (int) $this->connection->lastInsertId();
        $this->tripIds[] = $id;
        $browser = new KernelBrowser($this->kernel);
        $edit = '/admin/trajets/' . $id . '/modifier';
        $browser->loginUser($admin);
        $page = $browser->request('GET', '/admin/trajets/' . $id);
        $form = $page->filter('form[action="' . $edit . '"]')->form();
        $time = fn() => $this->connection->fetchOne('SELECT heure_depart FROM trajet WHERE id = ?', [$id]);
        $passenger = $this->account('ROLE_ENSEIGNANT', true);
        $this->connection->insert('reservation', [
            'trajet_id' => $id,
            'passager_id' => $passenger->getId(),
            'statut' => 'active',
            'reserve_le' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        $deliveries = fn() => $this->connection->fetchAllAssociative(
            'SELECT n.id, n.utilisateur_id, m.notification_id AS mail, p.id AS push
             FROM notification n LEFT JOIN ride_mail_outbox m ON m.notification_id = n.id
             LEFT JOIN push_outbox p ON p.notification_id = n.id
             WHERE n.utilisateur_id IN (?, ?) ORDER BY n.id, p.id',
            [$driver->getId(), $passenger->getId()],
        );
        $before = $deliveries();
        self::assertCount(1, $page->filter('#trip-date'));
        self::assertCount(1, $page->filter('#trip-direction'));
        $browser->submit($form);
        $page = $browser->followRedirect();
        self::assertStringContainsString('Aucune modification du trajet.', $page->text());
        self::assertSame($before, $deliveries());
        $form['heure'] = '08:15';
        $browser->loginUser($driver);
        $browser->submit($form);
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        self::assertSame('07:30:00', $time());

        $browser->loginUser($admin);
        $browser->request('POST', $edit, ['_csrf_token' => 'invalide'] + $form->getPhpValues());
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        self::assertSame('07:30:00', $time());

        $page = $browser->request('GET', '/admin/trajets/' . $id);
        $browser->submit($page->filter('form[action="' . $edit . '"]')->form(['heure' => '08:15']));
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame('08:15:00', $time());
        $page = $browser->followRedirect();
        self::assertStringContainsString('Le trajet a été modifié.', $page->text());
        $browser->submit($page->selectButton('Annuler le trajet')->form());
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame('annule', $this->connection->fetchOne('SELECT statut FROM trajet WHERE id = ?', [$id]));
        self::assertSame(
            1,
            (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM notification WHERE utilisateur_id = ? AND type = 'trajet_annule'",
                [$driver->getId()],
            ),
        );

        $page = $browser->followRedirect();
        $browser->submit($page->selectButton('Supprimer le trajet')->form());
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertFalse($this->connection->fetchOne('SELECT id FROM trajet WHERE id = ?', [$id]));
    }

    public function testConfigurationSectionsAndSecretAreSubmittedThroughCsrfForms(): void
    {
        $admin = $this->account('ROLE_ADMIN', true);
        $browser = new KernelBrowser($this->kernel);
        $browser->loginUser($admin);
        $page = $browser->request('GET', '/admin/configuration');
        self::assertSame(200, $browser->getResponse()->getStatusCode());
        self::assertSame('', $page->filter('#mail-password')->attr('value'));
        self::assertCount(0, $page->filter('[name=project_id]'));
        foreach (['Général', 'Sécurité', 'Courriels', 'Apparence', 'Projet ADE annuel'] as $heading) {
            self::assertStringContainsString($heading, $page->text());
        }
        $browser->request('POST', '/admin/configuration/reglages/general', [
            '_csrf_token' => 'invalid',
            'platform_name' => 'Invalid',
        ]);
        self::assertSame(403, $browser->getResponse()->getStatusCode());
    }

    public function testChangingTheMailSignaturePreservesTheEnvironmentTransport(): void
    {
        $admin = $this->account('ROLE_ADMIN', true);
        $browser = new KernelBrowser($this->kernel);
        $browser->disableReboot();
        $browser->loginUser($admin);
        $this->connection->beginTransaction();
        try {
            $this->connection->delete('parametre', ['cle' => 'mail_host']);
            $settings = $this->kernel
                ->getContainer()
                ->get('test.service_container')
                ->get(\App\Service\Admin\AdminSettings::class);
            $before = $settings->mailerDsn();

            $page = $browser->request('GET', '/admin/configuration');
            self::assertSame('', $page->filter('#mail-host')->attr('value'));
            $browser->submit(
                $page->selectButton('Enregistrer les courriels')->form(['mail_signature' => 'Signature mise à jour']),
            );

            self::assertSame(303, $browser->getResponse()->getStatusCode());
            self::assertSame('Signature mise à jour', $settings->text('mail_signature'));
            self::assertSame($before, $settings->mailerDsn());
            self::assertNull($settings->mailOverrideDsn());
        } finally {
            $this->connection->rollBack();
        }
    }

    public function testDemoAddressesReportNeitherDiagnosticNorResetAsSent(): void
    {
        $admin = $this->demoAccount('admin@sae501.fr', 'ROLE_ADMIN');
        $teacher = $this->demoAccount('florian.seitz@sae501.fr', 'ROLE_ENSEIGNANT');
        $browser = new KernelBrowser($this->kernel);
        $browser->loginUser($admin);

        $page = $browser->request('GET', '/admin/configuration');
        $browser->submit($page->selectButton('Envoyer un courriel de test à mon adresse')->form());
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertStringContainsString(
            'Cette adresse de démonstration ne reçoit pas',
            $browser->followRedirect()->text(),
        );

        $tokenCount = fn(): int => (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM jeton_compte WHERE utilisateur_id = ? AND type = 'reinitialisation'",
            [$teacher->getId()],
        );
        $before = $tokenCount();
        $page = $browser->request(
            'GET',
            '/admin/utilisateurs?' . http_build_query(['section' => 'demo', 'q' => $teacher->getUserIdentifier()]),
        );
        self::assertSame(200, $browser->getResponse()->getStatusCode());
        self::assertCount(1, $page->filter('tbody tr'));
        self::assertStringContainsString('Géré par le mode démo', $page->filter('tbody')->text());
        self::assertCount(0, $page->filter('tbody form'));

        $services = $this->kernel->getContainer()->get('test.service_container');
        self::assertFalse($services->get(PasswordReset::class)->requestForUser($teacher->getId()));
        self::assertSame($before, $tokenCount());

        $this->expectException(AdminOperationException::class);
        $services->get(AdminData::class)->changeUser($admin->getId(), $teacher->getId(), 'suspendre');
    }

    public function testNotificationCleanupRemovesAllAndRequiresAdminCsrf(): void
    {
        $admin = $this->account('ROLE_ADMIN', true);
        $teacher = $this->account('ROLE_ENSEIGNANT', true);
        $ids = [];
        foreach ([[], ['lue_le' => '2026-11-17 10:00:00'], ['masquee_le' => '2026-11-17 10:00:00']] as $status) {
            $this->connection->insert(
                'notification',
                $status + [
                    'utilisateur_id' => $teacher->getId(),
                    'type' => 'test',
                    'contenu' => 'Test nettoyage',
                ],
            );
            $ids[] = (int) $this->connection->lastInsertId();
        }
        $browser = new KernelBrowser($this->kernel);
        $browser->loginUser($teacher);
        $browser->request('POST', '/admin/notifications/nettoyer');
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        $browser->loginUser($admin);
        $browser->request('POST', '/admin/notifications/nettoyer', ['_csrf_token' => 'incorrect']);
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        self::assertSame(
            3,
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM notification WHERE utilisateur_id = ?', [
                $teacher->getId(),
            ]),
        );
        $page = $browser->request('GET', '/admin/notifications');
        self::assertGreaterThanOrEqual(3, $page->filter('tbody th .person-initials')->count());
        $form = $page->filter('#admin_notifications_clean-dialog')->selectButton('Supprimer')->form();
        $browser->submit($form, ['confirmation' => 'NON']);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertGreaterThan(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM notification'));

        $page = $browser->followRedirect();
        $form = $page->filter('#admin_notifications_clean-dialog')->selectButton('Supprimer')->form();
        $browser->submit($form, ['confirmation' => 'SUPPRIMER']);
        self::assertSame(303, $browser->getResponse()->getStatusCode());
        self::assertSame(
            [],
            array_map(
                'intval',
                $this->connection->fetchFirstColumn('SELECT id FROM notification WHERE utilisateur_id = ?', [
                    $teacher->getId(),
                ]),
            ),
        );
    }

    public function testUserCalendarIsAdminOnlyAndDistinguishesExamplesWithoutExposingLink(): void
    {
        $admin = $this->account('ROLE_ADMIN', true);
        $teacher = $this->account('ROLE_ENSEIGNANT', true);
        $this->connection->insert('calendrier_ade', [
            'utilisateur_id' => $teacher->getId(),
            'url_ical_chiffree' => 'private-calendar-secret',
            'statut_sync' => 'reussi',
        ]);
        $calendar = (int) $this->connection->lastInsertId();
        foreach (['unishare-demo-fixture', 'real-import-hash'] as $uid) {
            $this->connection->insert('creneau_cours', [
                'calendrier_id' => $calendar,
                'uid_ical' => $uid,
                'identifiant_occurrence' => 'test',
                'date_locale' => '2026-11-17',
                'debut_utc' => '2026-11-17 08:00:00',
                'fin_utc' => '2026-11-17 09:00:00',
            ]);
        }
        $browser = new KernelBrowser($this->kernel);
        $path = '/admin/utilisateurs/' . $teacher->getId() . '/calendrier';
        $browser->loginUser($teacher);
        $browser->request('GET', $path);
        self::assertSame(403, $browser->getResponse()->getStatusCode());
        $browser->loginUser($admin);
        $page = $browser->request('GET', $path);
        self::assertSame(200, $browser->getResponse()->getStatusCode());
        self::assertCount(2, $page->filter('tbody tr'));
        self::assertCount(1, $page->filter('#admin-title .person-initials'));
        self::assertStringContainsString('Exemple', $page->filter('tbody')->text());
        self::assertStringContainsString('Import ADE', $page->filter('tbody')->text());
        self::assertStringNotContainsString('private-calendar-secret', $browser->getResponse()->getContent());
        self::assertStringContainsString('no-store', $browser->getResponse()->headers->get('Cache-Control'));
    }

    private function demoAccount(string $email, string $role): User
    {
        $existing = $this->connection->fetchOne('SELECT id FROM utilisateur WHERE email = ?', [$email]);
        if ($existing === false) {
            return $this->account($role, true, $email);
        }

        return $this->kernel
            ->getContainer()
            ->get('test.service_container')
            ->get(\App\Security\UserProvider::class)
            ->loadUserByIdentifier($email);
    }

    private function account(string $role, bool $active, ?string $email = null): User
    {
        $email ??= bin2hex(random_bytes(8)) . '@example.invalid';
        $password = password_hash('test-fixture', PASSWORD_DEFAULT);
        $this->connection->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Camille',
            'nom' => 'Test',
            'mot_de_passe_hash' => $password,
            'role' => $role,
            'email_verifie_le' => '2026-11-17 12:00:00',
            'approuve_le' => $active ? '2026-11-17 12:00:00' : null,
            'cree_le' => '2026-11-17 12:00:00',
        ]);
        $id = (int) $this->connection->lastInsertId();
        $this->ids[] = $id;

        return new User($id, $email, 'Camille Test', $role, $password);
    }
}

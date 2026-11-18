<?php

namespace App\Tests\Functional\Admin;

use App\Kernel;
use App\Service\Admin\AdminOperationException;
use App\Service\Admin\AdminSettings;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

final class AdminSettingsTest extends TestCase
{
    private Kernel $kernel;
    private Connection $database;
    private AdminSettings $settings;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $this->database = $this->kernel->getContainer()->get('doctrine')->getConnection();
        self::assertStringEndsWith('_test', $this->database->fetchOne('SELECT DATABASE()'));
        $this->database->beginTransaction();
        $this->settings = new AdminSettings(
            new \App\Service\Persistence\OrmStore($this->kernel->getContainer()->get('doctrine')),
            'smtp://fallback:secret@smtp.example.invalid:587',
            'sender@example.invalid',
            'unit-test-application-secret',
        );
    }

    protected function tearDown(): void
    {
        $this->database->rollBack();
        $this->kernel->shutdown();
    }

    public function testSettingsArePersistedAndSmtpPasswordIsWriteOnly(): void
    {
        $this->settings->save([
            'platform_name' => 'UniShare IUT',
            'mail_host' => 'smtp.example.invalid',
            'mail_port' => '465',
            'mail_user' => 'test@example.invalid',
            'mail_password' => 'smtp-p@ss%',
            'mail_accueil' => 'Bonjour collègue,',
            'theme' => 'sombre',
        ]);

        $values = $this->settings->values();
        self::assertSame('UniShare IUT', $values['platform_name']);
        self::assertSame('sombre', $values['theme']);
        self::assertSame('', $values['mail_password']);
        self::assertTrue($values['smtp_configured']);
        $encrypted = $this->database->fetchOne("SELECT valeur FROM parametre WHERE cle = 'mail_password_encrypted'");
        self::assertStringNotContainsString('smtp-p@ss%', $encrypted);
        self::assertSame(
            'smtps://test%40example.invalid:smtp-p%40ss%25@smtp.example.invalid:465',
            $this->settings->mailerDsn(),
        );

        $this->settings->save(['mail_password' => '']);
        self::assertSame(
            $encrypted,
            $this->database->fetchOne("SELECT valeur FROM parametre WHERE cle = 'mail_password_encrypted'"),
        );
    }

    public function testInvalidRoleDoesNotPartiallySaveTheForm(): void
    {
        $before = $this->settings->text('platform_name');
        try {
            $this->settings->save(['platform_name' => 'Changed', 'default_register_role' => 'ROLE_ADMIN']);
            self::fail('An admin role must not be accepted for registrations.');
        } catch (AdminOperationException) {
            self::assertSame($before, $this->settings->text('platform_name'));
            self::assertSame('ROLE_ENSEIGNANT', $this->settings->text('default_register_role'));
        }
    }

    public function testSavingSmtpFormPreservesTheConfiguredTlsPolicyAndCredentials(): void
    {
        $settings = new AdminSettings(
            new \App\Service\Persistence\OrmStore($this->kernel->getContainer()->get('doctrine')),
            'smtp://fallback:secret@smtp.example.invalid:587?require_tls=true&local_domain=iut.example.invalid',
            'sender@example.invalid',
            'unit-test-application-secret',
        );
        $settings->save([
            'mail_host' => 'smtp.example.invalid',
            'mail_port' => '587',
            'mail_user' => 'fallback',
            'mail_password' => '',
        ]);
        $transport = \Symfony\Component\Mailer\Transport::fromDsn($settings->mailerDsn());
        self::assertInstanceOf(\Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport::class, $transport);
        self::assertTrue($transport->isTlsRequired());
        self::assertSame('iut.example.invalid', $transport->getLocalDomain());
        self::assertSame('fallback', $transport->getUsername());
        self::assertSame('secret', $transport->getPassword());
    }

    public function testImplicitTlsAndItsDefaultPortSurviveSavingMailSettings(): void
    {
        foreach (
            ['smtps://user:secret@smtp.example.invalid:4465', 'smtps://user:secret@smtp.example.invalid']
            as $dsn
        ) {
            $settings = new AdminSettings(
                new \App\Service\Persistence\OrmStore($this->kernel->getContainer()->get('doctrine')),
                $dsn,
                'sender@example.invalid',
                'unit-test-application-secret',
            );
            $values = $settings->values();
            $settings->save([
                'mail_host' => $values['mail_host'],
                'mail_port' => $values['mail_port'],
                'mail_user' => 'user',
            ]);
            $effective = \Symfony\Component\Mailer\Transport\Dsn::fromString($settings->mailerDsn());
            self::assertSame('smtps', $effective->getScheme());
            self::assertSame((int) (parse_url($dsn, PHP_URL_PORT) ?: 465), $effective->getPort());
            $this->database->delete('parametre', ['cle' => 'mail_host']);
            $this->database->delete('parametre', ['cle' => 'mail_port']);
        }
    }

    public function testUnauthenticatedRelayDoesNotIncludeAPreviousPasswordInItsDsn(): void
    {
        $this->settings->save([
            'mail_host' => 'relay.example.invalid',
            'mail_port' => '25',
            'mail_user' => '',
            'mail_password' => 'retained-secret',
        ]);
        $dsn = $this->settings->mailerDsn();
        self::assertSame('smtp://relay.example.invalid:25', $dsn);
        $transport = \Symfony\Component\Mailer\Transport::fromDsn($dsn);
        self::assertSame('', $transport->getUsername());
        self::assertSame('', $transport->getPassword());
    }

    public function testAdeRoomAliasesAreValidatedAndCanBeCleared(): void
    {
        $this->settings->changeAdeRoomAliases(" A2TP99_GEII \r\n\nSalle Jean-Martin\r\nA2TP99_GEII");
        self::assertSame("A2TP99_GEII\nSalle Jean-Martin", $this->settings->text(AdminSettings::ADE_ROOM_ALIASES));

        try {
            $this->settings->changeAdeRoomAliases('A2TP*');
            self::fail('Room aliases must be exact, without wildcards.');
        } catch (AdminOperationException) {
            self::assertSame("A2TP99_GEII\nSalle Jean-Martin", $this->settings->text(AdminSettings::ADE_ROOM_ALIASES));
        }

        $this->settings->changeAdeRoomAliases('');
        self::assertSame('', $this->settings->text(AdminSettings::ADE_ROOM_ALIASES));
    }

    public function testThemeAndReadableMailColorAreValidated(): void
    {
        $this->settings->save(['mail_couleur' => '#273486', 'theme' => 'clair']);
        self::assertSame('#273486', $this->settings->text('mail_couleur'));

        $this->expectException(AdminOperationException::class);
        $this->settings->save(['mail_couleur' => '#ffffff']);
    }
}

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

    public function testZeroSmtpUsernameIsRejectedWithoutChangingSettingsAndZeroPasswordRemainsValid(): void
    {
        $this->settings->save([
            'mail_host' => 'smtp.example.invalid',
            'mail_port' => '465',
            'mail_user' => 'fixture',
            'mail_password' => '0',
        ]);
        $before = $this->database->fetchAllKeyValue('SELECT cle, valeur FROM parametre ORDER BY cle');
        $dsn = \Symfony\Component\Mailer\Transport\Dsn::fromString($this->settings->mailerDsn());
        self::assertSame('0', $dsn->getPassword());

        try {
            $this->settings->save([
                'mail_from' => 'another@example.invalid',
                'mail_host' => 'other.example.invalid',
                'mail_user' => '0',
                'mail_password' => 'different-password',
            ]);
            self::fail('L’identifiant SMTP 0 doit être refusé.');
        } catch (AdminOperationException $exception) {
            self::assertStringContainsString('mail_user', $exception->getMessage());
        }
        self::assertSame($before, $this->database->fetchAllKeyValue('SELECT cle, valeur FROM parametre ORDER BY cle'));
    }

    public function testAuthenticatedOverrideRequiresTlsAndDoesNotReuseAnotherEndpointIdentityOptions(): void
    {
        $defaultDsn =
            'smtp://fallback:secret@smtp.example.invalid:587?auto_tls=false&require_tls=false' .
            '&verify_peer=false&peer_fingerprint=fixture&local_domain=iut.example.invalid';
        $settings = new AdminSettings(
            new \App\Service\Persistence\OrmStore($this->kernel->getContainer()->get('doctrine')),
            $defaultDsn,
            'sender@example.invalid',
            'unit-test-application-secret',
        );
        self::assertSame($defaultDsn, $settings->mailerDsn());
        $settings->save([
            'mail_host' => 'smtp.example.invalid',
            'mail_port' => '587',
            'mail_user' => 'fallback',
        ]);
        $sameRelay = \Symfony\Component\Mailer\Transport\Dsn::fromString($settings->mailerDsn());
        self::assertSame('fixture', $sameRelay->getOption('peer_fingerprint'));
        self::assertFalse($sameRelay->getBooleanOption('verify_peer', true));

        foreach (
            [
                ['mail_host' => 'smtp.example.invalid', 'mail_port' => '2525'],
                ['mail_host' => 'other.example.invalid', 'mail_port' => '587'],
            ]
            as $relay
        ) {
            $settings->save($relay + ['mail_password' => 'new-password']);
            $changed = \Symfony\Component\Mailer\Transport\Dsn::fromString($settings->mailerDsn());
            self::assertTrue($changed->getBooleanOption('auto_tls'));
            self::assertTrue($changed->getBooleanOption('require_tls'));
            self::assertNull($changed->getOption('peer_fingerprint'));
            self::assertTrue($changed->getBooleanOption('verify_peer', true));
            self::assertSame('iut.example.invalid', $changed->getOption('local_domain'));
        }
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
            self::assertSame($dsn, $settings->mailerDsn());
            self::assertNull($settings->mailOverrideDsn());
            $effective = (new \App\Service\Notification\UniShareSmtpTransportFactory())->create(
                \Symfony\Component\Mailer\Transport\Dsn::fromString($settings->mailerDsn()),
            );
            self::assertInstanceOf(\App\Service\Notification\UniShareSmtpTransport::class, $effective);
            self::assertTrue($effective->getStream()->isTLS());
            self::assertSame((int) (parse_url($dsn, PHP_URL_PORT) ?: 465), $effective->getStream()->getPort());
            $this->database->delete('parametre', ['cle' => 'mail_host']);
            $this->database->delete('parametre', ['cle' => 'mail_port']);
        }
    }

    public function testEnvironmentPasswordOnlyAppliesToItsRelayAndAccount(): void
    {
        foreach (
            [
                ['mail_host' => 'other.example.invalid'],
                ['mail_host' => 'smtp.example.invalid', 'mail_port' => '2525'],
                ['mail_host' => 'smtp.example.invalid', 'mail_user' => 'other-account'],
            ]
            as $change
        ) {
            try {
                $this->settings->save($change + ['mail_password' => '']);
                self::fail('A changed authenticated relay requires its own password.');
            } catch (AdminOperationException $error) {
                self::assertStringContainsString('Renseignez le mot de passe SMTP', $error->getMessage());
            }
            self::assertSame('', $this->settings->text('mail_host'));
        }

        $this->database->insert('parametre', ['cle' => 'mail_host', 'valeur' => 'other.example.invalid']);
        self::assertFalse($this->settings->values()['smtp_configured']);
        self::assertSame('smtp', $this->settings->mailerScheme());
        $this->expectException(AdminOperationException::class);
        $this->settings->mailerDsn();
    }

    public function testExistingStoredPasswordIsBoundToItsCurrentRelay(): void
    {
        $this->settings->save([
            'mail_host' => 'local.example.invalid',
            'mail_port' => '587',
            'mail_user' => 'local-user',
            'mail_password' => 'local-password',
        ]);
        $this->database->delete('parametre', ['cle' => 'mail_password_relay']);
        $expected = 'smtp://local-user:local-password@local.example.invalid:587?auto_tls=true&require_tls=true';
        self::assertSame($expected, $this->settings->mailerDsn());

        try {
            $this->settings->save(['mail_host' => 'other.example.invalid', 'mail_password' => '']);
            self::fail('A legacy password must stay bound to its original relay.');
        } catch (AdminOperationException) {
            self::assertSame($expected, $this->settings->mailerDsn());
        }

        $this->settings->save(['mail_password' => '']);
        self::assertNotSame('', $this->settings->text('mail_password_relay'));
        self::assertSame($expected, $this->settings->mailerDsn());
        $this->settings->save(['mail_host' => 'other.example.invalid', 'mail_password' => 'different-password']);
        self::assertSame(
            'smtp://local-user:different-password@other.example.invalid:587?auto_tls=true&require_tls=true',
            $this->settings->mailerDsn(),
        );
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

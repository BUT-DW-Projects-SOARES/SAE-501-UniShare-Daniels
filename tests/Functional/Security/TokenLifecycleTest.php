<?php

namespace App\Tests\Functional\Security;

use App\Kernel;
use App\Security\User;
use App\Service\Admin\AdminSettings;
use App\Service\Notification\UniShareMailer;
use App\Service\Persistence\OrmStore;
use App\Service\Security\PasswordReset;
use App\Service\Security\RegistrationService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class TokenLifecycleTest extends TestCase
{
    private Kernel $kernel;
    private OrmStore $orm;
    private RegistrationService $registration;
    private PasswordReset $reset;
    private array $messages = [];
    private bool $fail = false;
    private array $emails = [];
    private $duringSend = null;
    private UniShareMailer $mailer;
    private PasswordHasherFactory $hashers;
    private AdminSettings $settings;

    protected function setUp(): void
    {
        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $container = $this->kernel->getContainer();
        $this->orm = new OrmStore($container->get('doctrine'));
        self::assertStringEndsWith('_test', $this->orm->connection()->fetchOne('SELECT DATABASE()'));
        $settings = new AdminSettings($this->orm, 'null://null', 'sender@example.invalid', 'fixture-secret');
        $transport = $this->createMock(MailerInterface::class);
        $transport->method('send')->willReturnCallback(function (Email $message): void {
            if ($this->fail) {
                throw new TransportException('Fixture failure');
            }
            $this->messages[] = $message;
            $callback = $this->duringSend;
            $this->duringSend = null;
            if ($callback !== null) {
                $callback($message);
            }
        });
        $mailer = new UniShareMailer(
            $transport,
            new NullLogger(),
            $container->get('router'),
            new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates')),
            'sender@example.invalid',
            'null://null',
            'https://example.invalid',
            'test',
            $settings,
        );
        $this->mailer = $mailer;
        $this->settings = $settings;
        $hashers = new PasswordHasherFactory([User::class => ['algorithm' => 'bcrypt', 'cost' => 4]]);
        $this->hashers = $hashers;
        $this->registration = new RegistrationService($this->orm, $hashers, $mailer, $settings);
        $this->reset = new PasswordReset($this->orm, $mailer, $hashers, $settings);
    }

    protected function tearDown(): void
    {
        if ($this->orm->connection()->isTransactionActive()) {
            $this->orm->connection()->rollBack();
        }
        foreach ($this->emails as $email) {
            $this->orm->connection()->delete('utilisateur', ['email' => $email]);
        }
        $this->kernel->shutdown();
    }

    public function testValidationResendKeepsInitialExpiryAndOldLinkWhenSmtpFails(): void
    {
        $email = $this->emails[] = bin2hex(random_bytes(8)) . '@example.invalid';
        $this->registration->register($email, 'Camille', 'Test', 'HAG-1', 'registration-password');
        $id = $this->orm->one('utilisateur', ['email' => $email])['id'];
        $first = $this->token('validation');
        $expiry = (string) $this->orm->connection()->fetchOne('SELECT UTC_TIMESTAMP() + INTERVAL 2 DAY');
        $this->orm->update('jeton_compte', ['expire_le' => $expiry], ['utilisateur_id' => $id]);
        $this->orm->insert('jeton_compte', [
            'utilisateur_id' => $id,
            'type' => 'validation_email',
            'jeton_hash' => bin2hex(random_bytes(32)),
            'expire_le' => '2000-01-01 00:00:00',
        ]);
        $this->fail = true;
        $this->registration->resend($email);
        $tokens = $this->orm->rows('jeton_compte', ['utilisateur_id' => $id]);
        self::assertCount(2, $tokens);
        self::assertNull($tokens[0]['utilise_le']);
        self::assertSame(hash('sha256', $first), $tokens[0]['jeton_hash']);
        $this->fail = false;
        $deliveryStarted = null;
        $this->duringSend = function () use (&$deliveryStarted): void {
            $deliveryStarted = $this->orm->connection()->fetchOne('SELECT UTC_TIMESTAMP()');
            $this->orm->connection()->fetchOne('SELECT SLEEP(1.05)');
        };
        $this->registration->resend($email);
        self::assertGreaterThan(
            $deliveryStarted,
            $this->orm->one('jeton_compte', ['jeton_hash' => hash('sha256', $first)])['utilise_le'],
        );
        self::assertCount(2, $this->messages);
        $next = $this->token('validation');
        self::assertNotSame($first, $next);
        self::assertFalse($this->registration->verify($first, 'new-registration-password'));
        foreach ($this->orm->rows('jeton_compte', ['utilisateur_id' => $id]) as $token) {
            if ($token['expire_le'] !== '2000-01-01 00:00:00') {
                self::assertSame($expiry, $token['expire_le']);
            }
        }
        $this->registration->resend($email);
        self::assertCount(2, $this->messages);
        self::assertTrue($this->registration->verify($next, 'new-registration-password'));
        self::assertFalse($this->registration->verify($next, 'new-registration-password'));
    }

    public function testNewPasswordResetInvalidatesPreviousLinksAndFailedSmtpCanBeRetried(): void
    {
        $email = $this->emails[] = bin2hex(random_bytes(8)) . '@example.invalid';
        $user = $this->orm->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Camille',
            'nom' => 'Test',
            'role' => 'ROLE_ENSEIGNANT',
            'mot_de_passe_hash' => 'fixture',
            'cree_le' => '2020-01-01 00:00:00',
            'email_verifie_le' => '2020-01-01 00:00:00',
            'approuve_le' => '2020-01-01 00:00:00',
        ]);
        self::assertTrue($this->reset->requestForEmail($email));
        $old = $this->token('reset-mot-de-passe');
        $this->orm->update(
            'jeton_compte',
            ['expire_le' => (string) $this->orm->connection()->fetchOne('SELECT UTC_TIMESTAMP() + INTERVAL 30 MINUTE')],
            ['utilisateur_id' => $user->getId()],
        );
        $this->fail = true;
        self::assertFalse($this->reset->requestForEmail($email));
        $oldRow = $this->orm->one('jeton_compte', ['jeton_hash' => hash('sha256', $old)]);
        self::assertNull($oldRow['utilise_le']);
        self::assertCount(1, $this->orm->rows('jeton_compte', ['utilisateur_id' => $user->getId()]));
        $this->fail = false;
        self::assertTrue($this->reset->requestForEmail($email));
        $next = $this->token('reset-mot-de-passe');
        self::assertFalse($this->reset->reset($old, 'new-password-after-reset'));
        self::assertTrue($this->reset->reset($next, 'new-password-after-reset'));
        self::assertFalse($this->reset->reset($next, 'new-password-after-reset'));
        $this->fail = true;
        self::assertFalse($this->reset->requestForEmail($email));
        self::assertSame(2, count($this->messages));
        $this->fail = false;
        self::assertTrue($this->reset->requestForEmail($email));
        self::assertCount(3, $this->messages);
    }

    public function testResendIsCommittedAndDoesNotBlockVerificationOrCompetingRequestsDuringSmtp(): void
    {
        $email = $this->emails[] = bin2hex(random_bytes(8)) . '@example.invalid';
        $this->registration->register($email, 'Camille', 'Test', 'HAG-1', 'registration-password');
        $old = $this->token('validation');
        $other = new Kernel('test', false);
        $other->boot();
        try {
            $store = new OrmStore($other->getContainer()->get('doctrine'));
            $registration = new RegistrationService($store, $this->hashers, $this->mailer, $this->settings);
            $this->duringSend = function (Email $message) use ($email, $old, $store, $registration): void {
                self::assertFalse($this->orm->connection()->isTransactionActive());
                preg_match('~/validation/([a-f0-9]{64})~', $message->getTextBody(), $matches);
                self::assertNotNull($store->one('jeton_compte', ['jeton_hash' => hash('sha256', $matches[1])]));
                $registration->resend($email);
                self::assertCount(2, $this->messages);
                $store->connection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
                self::assertTrue($registration->verify($old, 'new-registration-password'));
            };
            $this->registration->resend($email);
            self::assertNotNull($store->one('utilisateur', ['email' => $email])['email_verifie_le']);
        } finally {
            $other->shutdown();
        }
    }

    public function testConcurrentResetRequestCannotReplaceTheTokenBeingDelivered(): void
    {
        $email = $this->emails[] = bin2hex(random_bytes(8)) . '@example.invalid';
        $this->orm->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Camille',
            'nom' => 'Test',
            'role' => 'ROLE_ENSEIGNANT',
            'mot_de_passe_hash' => 'fixture',
            'cree_le' => '2020-01-01 00:00:00',
            'email_verifie_le' => '2020-01-01 00:00:00',
            'approuve_le' => '2020-01-01 00:00:00',
        ]);
        $other = new Kernel('test', false);
        $other->boot();
        try {
            $store = new OrmStore($other->getContainer()->get('doctrine'));
            $reset = new PasswordReset($store, $this->mailer, $this->hashers, $this->settings);
            $this->duringSend = function (Email $message) use ($email, $store, $reset): void {
                self::assertFalse($this->orm->connection()->isTransactionActive());
                preg_match('~/reset-mot-de-passe/([a-f0-9]{64})~', $message->getTextBody(), $matches);
                self::assertNotNull($store->one('jeton_compte', ['jeton_hash' => hash('sha256', $matches[1])]));
                $store
                    ->connection()
                    ->executeStatement(
                        'UPDATE jeton_compte SET expire_le = UTC_TIMESTAMP() + INTERVAL 30 MINUTE WHERE jeton_hash = ?',
                        [hash('sha256', $matches[1])],
                    );
                self::assertFalse($reset->requestForEmail($email));
            };
            self::assertTrue($this->reset->requestForEmail($email));
            self::assertCount(1, $this->messages);
            self::assertTrue($reset->reset($this->token('reset-mot-de-passe'), 'new-password-after-reset'));
        } finally {
            $other->shutdown();
        }
    }

    public function testResetFailureLeavesThePreviouslyDeliveredLinkUsable(): void
    {
        $email = $this->emails[] = bin2hex(random_bytes(8)) . '@example.invalid';
        $user = $this->orm->insert('utilisateur', [
            'email' => $email,
            'prenom' => 'Camille',
            'nom' => 'Test',
            'role' => 'ROLE_ENSEIGNANT',
            'mot_de_passe_hash' => 'fixture',
            'cree_le' => '2020-01-01 00:00:00',
            'email_verifie_le' => '2020-01-01 00:00:00',
            'approuve_le' => '2020-01-01 00:00:00',
        ]);
        self::assertTrue($this->reset->requestForEmail($email));
        $old = $this->token('reset-mot-de-passe');
        $this->orm
            ->connection()
            ->executeStatement(
                'UPDATE jeton_compte SET expire_le = UTC_TIMESTAMP() + INTERVAL 30 MINUTE WHERE utilisateur_id = ?',
                [$user->getId()],
            );
        $this->fail = true;
        self::assertFalse($this->reset->requestForEmail($email));
        self::assertTrue($this->reset->reset($old, 'new-password-after-reset'));
        self::assertFalse($this->reset->reset($old, 'new-password-after-reset'));
    }

    private function token(string $path): string
    {
        self::assertSame(
            1,
            preg_match('~/' . $path . '/([a-f0-9]{64})~', end($this->messages)->getTextBody(), $matches),
        );
        return $matches[1];
    }
}

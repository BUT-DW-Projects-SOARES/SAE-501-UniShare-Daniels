<?php

namespace App\Tests\Functional\Notification;

use App\Kernel;
use App\Service\Admin\AdminSettings;
use App\Service\Notification\ConfigurableMailerTransport;
use App\Service\Notification\MailDeliveryOutcome;
use App\Service\Notification\UniShareMailer;
use App\Service\Notification\UniShareSmtpTransport;
use App\Service\Persistence\OrmStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mime\Email;

final class ConfigurableMailerTransportTest extends TestCase
{
    public function testContainerSelectsTheUniShareTransportForBothSmtpSchemes(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        try {
            $factory = $kernel->getContainer()->get('test.service_container')->get('mailer.transport_factory');
            $smtp = $factory->fromString('smtp://fixture:secret@smtp.example.invalid:587?require_tls=true');
            $smtps = $factory->fromString('smtps://0:0@smtp.example.invalid');

            self::assertInstanceOf(UniShareSmtpTransport::class, $smtp);
            self::assertInstanceOf(UniShareSmtpTransport::class, $smtps);
            self::assertTrue($smtp->isAutoTls());
            self::assertTrue($smtp->isTlsRequired());
            self::assertFalse($smtp->getStream()->isTLS());
            self::assertSame('fixture', $smtp->getUsername());
            self::assertSame(587, $smtp->getStream()->getPort());
            self::assertTrue($smtps->getStream()->isTLS());
            self::assertSame('0', $smtps->getUsername());
            self::assertSame('0', $smtps->getPassword());
            self::assertSame(465, $smtps->getStream()->getPort());
        } finally {
            $kernel->shutdown();
        }
    }

    public function testInjectedMailerUsesTheContainerDecoratorAfterStoredSmtpChanges(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        $orm = new OrmStore($container->get('doctrine'));
        $db = $orm->connection();
        self::assertStringEndsWith('_test', $db->fetchOne('SELECT DATABASE()'));
        $db->beginTransaction();
        try {
            $dispatcher = $container->get('event_dispatcher');
            $events = [];
            foreach ([MessageEvent::class, SentMessageEvent::class] as $event) {
                $dispatcher->addListener($event, static function (object $message) use (&$events): void {
                    $events[] = $message::class;
                });
            }
            $hosts = [];
            $factory = $this->createMock(TransportFactoryInterface::class);
            $factory
                ->method('supports')
                ->willReturnCallback(static fn(Dsn $dsn): bool => in_array($dsn->getScheme(), ['smtp', 'smtps'], true));
            $factory
                ->expects(self::exactly(2))
                ->method('create')
                ->willReturnCallback(static function (Dsn $dsn) use (&$hosts, $dispatcher): NullTransport {
                    $hosts[] = $dsn->getHost();
                    return new NullTransport($dispatcher);
                });
            $container->set(
                'mailer.transport_factory',
                new Transport([$factory, new \Symfony\Component\Mailer\Transport\NullTransportFactory($dispatcher)]),
            );
            $settings = $container->get(AdminSettings::class);
            $settings->save(['mail_host' => 'first.example.invalid', 'mail_user' => '']);
            $mailer = $container->get(UniShareMailer::class);
            self::assertTrue($mailer->send('recipient@example.invalid', 'First', 'Test'));
            self::assertTrue($mailer->send('recipient@example.invalid', 'Reused', 'Test'));
            $settings->save(['mail_host' => 'second.example.invalid']);
            self::assertTrue($mailer->send('recipient@example.invalid', 'Changed', 'Test'));
            self::assertSame(['first.example.invalid', 'second.example.invalid'], $hosts);
            self::assertSame(
                3,
                count(array_filter($events, static fn(string $event): bool => $event === SentMessageEvent::class)),
            );
            self::assertGreaterThanOrEqual(
                3,
                count(array_filter($events, static fn(string $event): bool => $event === MessageEvent::class)),
            );
            $dispatcher->addListener(SentMessageEvent::class, static function (): never {
                throw new UnexpectedResponseException('SMTP unavailable after receipt', 421);
            });
            self::assertSame(
                MailDeliveryOutcome::Sent,
                $mailer->sendRideNotification('recipient@example.invalid', 'Message'),
            );
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $kernel->shutdown();
        }
    }

    public function testDatabaseConfigurationReusesTransportAndRetainsMailerEvents(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        $orm = new OrmStore($kernel->getContainer()->get('doctrine'));
        $db = $orm->connection();
        self::assertStringEndsWith('_test', $db->fetchOne('SELECT DATABASE()'));
        $db->beginTransaction();
        try {
            $orm->delete('parametre', ['cle' => 'mail_host']);
            $settings = new AdminSettings($orm, 'null://null', 'sender@example.invalid', 'fixture-secret');
            $dispatcher = new EventDispatcher();
            $events = [];
            foreach ([MessageEvent::class, SentMessageEvent::class] as $name) {
                $dispatcher->addListener($name, static function (object $event) use (&$events): void {
                    $events[] = $event::class;
                });
            }
            $factory = $this->createMock(TransportFactoryInterface::class);
            $factory->method('supports')->willReturn(true);
            $factory
                ->expects(self::exactly(2))
                ->method('create')
                ->willReturnCallback(static fn(Dsn $dsn) => new NullTransport($dispatcher));
            $default = new NullTransport($dispatcher);
            $transport = new ConfigurableMailerTransport($default, $settings, new Transport([$factory]));
            self::assertSame($default, $transport->effectiveTransport());
            $settings->save([
                'mail_host' => 'smtp.example.invalid',
                'mail_user' => 'fixture',
                'mail_password' => 'private-fixture-password',
            ]);
            $first = $transport->effectiveTransport();
            self::assertSame($first, $transport->effectiveTransport());
            $email = (new Email())
                ->from('sender@example.invalid')
                ->to('recipient@example.invalid')
                ->subject('Fixture')
                ->text('Test');
            $transport->send($email);
            $settings->save(['mail_host' => 'next.example.invalid', 'mail_password' => 'next-fixture-password']);
            self::assertNotSame($first, $transport->effectiveTransport());
            $transport->send($email);
            self::assertSame(
                [MessageEvent::class, SentMessageEvent::class, MessageEvent::class, SentMessageEvent::class],
                $events,
            );
            self::assertStringNotContainsString('private-fixture-password', (string) $transport);
            $settings->save(['mail_host' => '']);
            self::assertSame($default, $transport->effectiveTransport());
        } finally {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            $kernel->shutdown();
        }
    }
}

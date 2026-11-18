<?php

namespace App\Tests\Unit\Notification;

use App\Service\Admin\AdminSettings;
use App\Service\Notification\MailTransportConfigurationException;
use App\Service\Notification\MailDeliveryOutcome;
use App\Service\Notification\UniShareMailer;
use App\Service\Notification\UniShareSmtpTransport;
use App\Service\Persistence\OrmStore;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RuntimeException as MimeRuntimeException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\FilesystemLoader;

final class UniShareMailerTest extends TestCase
{
    public function testProductionLinksUseTheCanonicalHostAndApplicationSubdirectory(): void
    {
        $router = $this->createMock(UrlGeneratorInterface::class);
        $router
            ->expects(self::once())
            ->method('generate')
            ->with('unishare_verify_email', ['token' => 'fixture-token'])
            ->willReturn('/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1/validation/fixture-token');
        $context = new RequestContext();
        $context->setBaseUrl('/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1');
        $context->setHost('untrusted-host.example');
        $router->method('getContext')->willReturn($context);

        $mail = $this->service($this->createStub(MailerInterface::class), $router);
        self::assertSame(
            'https://soares.etu.mmi-unistra.fr/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1/validation/fixture-token',
            $mail->link('unishare_verify_email', ['token' => 'fixture-token']),
        );
    }

    public function testMailContainsTheIutLayoutAnEscapedBodyAndAnAccessibleTextVersion(): void
    {
        $transport = $this->createMock(MailerInterface::class);
        $transport->expects(self::once())->method('send')->with(
            self::callback(static function (Email $mail): bool {
                self::assertSame('recipient@example.invalid', $mail->getTo()[0]->getAddress());
                self::assertSame('sender@example.invalid', $mail->getFrom()[0]->getAddress());
                self::assertStringContainsString('IUT Haguenau', $mail->getHtmlBody());
                self::assertStringContainsString('Université de Strasbourg', $mail->getHtmlBody());
                self::assertStringNotContainsString('<script>', $mail->getHtmlBody());
                self::assertStringContainsString('&lt;script&gt;', $mail->getHtmlBody());
                self::assertStringContainsString('https://example.invalid/confirmation', $mail->getTextBody());
                self::assertStringContainsString('Confirmer', $mail->getHtmlBody());
                self::assertStringContainsString('cid:unishare-logo', $mail->getHtmlBody());
                self::assertCount(1, $mail->getAttachments());
                self::assertSame('inline', $mail->getAttachments()[0]->getDisposition());
                self::assertSame('image', $mail->getAttachments()[0]->getMediaType());
                self::assertSame('png', $mail->getAttachments()[0]->getMediaSubtype());
                $document = new \DOMDocument();
                @$document->loadHTML($mail->getHtmlBody());
                $xpath = new \DOMXPath($document);
                self::assertGreaterThanOrEqual(2, $xpath->query('//table[@role="presentation"]')->length);
                self::assertSame(0, $xpath->query('//header|//main|//footer')->length);
                self::assertSame(2, $xpath->query('//td[@bgcolor="#22398E"]')->length);

                return true;
            }),
        );

        $mail = $this->service($transport, $this->createStub(UrlGeneratorInterface::class));
        self::assertTrue(
            $mail->send(
                'recipient@example.invalid',
                'Confirmation',
                '<script>test</script>',
                'https://example.invalid/confirmation',
                'Confirmer',
            ),
        );
    }

    public function testProductionRefusesTheNullTransport(): void
    {
        $transport = $this->createMock(MailerInterface::class);
        $transport->expects(self::never())->method('send');
        $mail = $this->service($transport, $this->createStub(UrlGeneratorInterface::class), 'null://null');
        self::assertFalse($mail->send('recipient@example.invalid', 'Test', 'Message'));
    }

    public function testDemoRecipientsNeverWaitForTheSmtpTransport(): void
    {
        $transport = $this->createMock(MailerInterface::class);
        $transport->expects(self::never())->method('send');
        $mail = $this->service($transport, $this->createStub(UrlGeneratorInterface::class));
        foreach (['admin@sae501.fr', 'florian.seitz@sae501.fr', 'daniels.soares@sae501.fr'] as $recipient) {
            self::assertTrue($mail->send($recipient, 'Notification', 'Message'));
            self::assertFalse(
                $mail->sendAccountLink($recipient, 'Lien', 'Message', 'https://example.invalid', 'Ouvrir'),
            );
        }
    }

    public function testTransportFailureReturnsFalse(): void
    {
        $transport = $this->createMock(MailerInterface::class);
        $transport->method('send')->willThrowException(new TransportException('Fixture transport failure'));
        $mail = $this->service($transport, $this->createStub(UrlGeneratorInterface::class));
        self::assertFalse($mail->send('recipient@example.invalid', 'Test', 'Message'));
    }

    public function testAccountLinkDistinguishesAConfirmedRefusalFromALostReply(): void
    {
        foreach (
            [
                [null, true],
                [new UnexpectedResponseException('Explicit SMTP rejection', 550), false],
                [new MailTransportConfigurationException('Configuration unavailable'), false],
                [new TransportException('Connection closed while waiting for the reply'), null],
                [new UnexpectedResponseException('Empty SMTP reply'), null],
            ]
            as [$failure, $expected]
        ) {
            $transport = $this->createMock(MailerInterface::class);
            $transport
                ->expects(self::once())
                ->method('send')
                ->willReturnCallback(static function () use ($failure): void {
                    if ($failure !== null) {
                        throw $failure;
                    }
                });
            $mail = $this->service($transport, $this->createStub(UrlGeneratorInterface::class));
            self::assertSame(
                $expected,
                $mail->sendAccountLink(
                    'recipient@example.invalid',
                    'Lien',
                    'Message',
                    'https://example.invalid',
                    'Ouvrir',
                ),
            );
        }
    }

    public function testKnownPreparationErrorsAreLoggedWithoutCallingTheTransport(): void
    {
        $transport = $this->createMock(MailerInterface::class);
        $transport->expects(self::never())->method('send');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(3))->method('warning')->with('La préparation d’un courriel UniShare a échoué.');
        $router = $this->createStub(UrlGeneratorInterface::class);

        self::assertFalse(
            $this->service($transport, $router, logger: $logger)->send('invalid address', 'Test', 'Message'),
        );
        $missingTemplate = $this->service(
            $transport,
            $router,
            twig: new Environment(new ArrayLoader()),
            logger: $logger,
        );
        self::assertFalse($missingTemplate->send('recipient@example.invalid', 'Test', 'Message'));
        $missingLogo = $this->service($transport, $router, logger: $logger, projectDirectory: __DIR__);
        self::assertFalse($missingLogo->send('recipient@example.invalid', 'Test', 'Message'));
    }

    public function testSmtpFailureAfterConfirmedHandoffNeverSchedulesAnotherDelivery(): void
    {
        $dispatcher = new EventDispatcher();
        foreach ([true, false] as $accepted) {
            $transport = $this->createMock(MailerInterface::class);
            $transport
                ->expects(self::once())
                ->method('send')
                ->willReturnCallback(static function (Email $mail) use ($dispatcher, $accepted): never {
                    $sent = clone $mail;
                    if (!$accepted) {
                        $sent->getHeaders()->remove('Message-ID');
                        $sent->getHeaders()->addIdHeader('Message-ID', $sent->generateMessageId());
                    }
                    $dispatcher->dispatch(new SentMessageEvent(new SentMessage($sent, Envelope::create($sent))));
                    throw new UnexpectedResponseException('SMTP service unavailable', 421);
                });
            $mail = $this->service(
                $transport,
                $this->createStub(UrlGeneratorInterface::class),
                dispatcher: $dispatcher,
            );
            self::assertSame(
                $accepted ? MailDeliveryOutcome::Sent : MailDeliveryOutcome::Retryable,
                $mail->sendRideNotification('recipient@example.invalid', 'Message'),
            );
            self::assertFalse($dispatcher->hasListeners(SentMessageEvent::class));
        }
    }

    public function testSmtpFailuresAreClassifiedByTheProtocolStage(): void
    {
        $greeting = ["220 Ready\r\n", "250-localhost\r\n", "250 AUTH PLAIN\r\n"];
        $envelope = ["235 Authenticated\r\n", "250 Sender OK\r\n", "250 Recipient OK\r\n"];
        foreach (
            [
                [[], MailDeliveryOutcome::Retryable, false, false],
                [
                    [...$greeting, "454 Temporary authentication failure\r\n", "250 Reset\r\n"],
                    MailDeliveryOutcome::Retryable,
                    true,
                    false,
                ],
                [
                    [...$greeting, "535 Authentication rejected\r\n", "250 Reset\r\n"],
                    MailDeliveryOutcome::Rejected,
                    true,
                    false,
                ],
                [
                    [...$greeting, ...$envelope, new TransportException('Connection closed before 354')],
                    MailDeliveryOutcome::Retryable,
                    true,
                    false,
                ],
                [[...$greeting, ...$envelope, "354 Continue\r\n"], MailDeliveryOutcome::Retryable, true, false, true],
                [
                    [...$greeting, ...$envelope, "354 Continue\r\n", new TransportException('Lost final SMTP reply')],
                    MailDeliveryOutcome::Uncertain,
                    true,
                    true,
                ],
                [
                    [...$greeting, ...$envelope, "354 Continue\r\n", "451 Temporary refusal\r\n", "250 Reset\r\n"],
                    MailDeliveryOutcome::Retryable,
                    true,
                    true,
                ],
            ]
            as $case
        ) {
            [$responses, $expected, $authStarted, $terminatorAttempted] = $case;
            $dispatcher = new EventDispatcher();
            $stream = new class ($responses, $case[4] ?? false) extends AbstractStream {
                public array $commands = [];

                public function __construct(public array $responses, private readonly bool $failOnBody) {}

                public function initialize(): void
                {
                    if ($this->responses === []) {
                        throw new TransportException('Connection refused');
                    }
                }

                public function readLine(): string
                {
                    $response = array_shift($this->responses);
                    if ($response instanceof TransportException) {
                        throw $response;
                    }

                    return $response ?? "221 Closing\r\n";
                }

                public function write(string $bytes, bool $debug = true): void
                {
                    if ($debug) {
                        $this->commands[] = $bytes;
                    } elseif ($this->failOnBody) {
                        throw new TransportException('Connection closed while writing message body');
                    }
                }

                public function flush(): void {}

                public function disableTls(): void {}

                public function setHost(string $host): void {}

                public function setPort(int $port): void {}

                public function isTLS(): bool
                {
                    return false;
                }

                protected function getReadConnectionDescription(): string
                {
                    return 'scripted SMTP';
                }
            };
            $transport = new UniShareSmtpTransport('localhost', 25, false, $dispatcher, stream: $stream);
            $transport->setUsername('fixture')->setPassword('fixture');
            $mail = $this->service(
                new Mailer($transport),
                $this->createStub(UrlGeneratorInterface::class),
                dispatcher: $dispatcher,
            );
            self::assertSame($expected, $mail->sendRideNotification('recipient@example.invalid', 'Message'));
            self::assertSame(
                $authStarted,
                count(
                    array_filter(
                        $stream->commands,
                        static fn(string $command): bool => str_starts_with($command, 'AUTH PLAIN'),
                    ),
                ) === 1,
            );
            self::assertSame($terminatorAttempted, in_array("\r\n.\r\n", $stream->commands, true));
            self::assertSame([], $stream->responses);
            $transport->stop();
        }
    }

    public function testUnexpectedErrorFromTheTransportLeavesTheOutcomeUnknown(): void
    {
        $transport = $this->createMock(MailerInterface::class);
        $failure = new MimeRuntimeException('Fixture failure after transport handoff');
        $transport->expects(self::once())->method('send')->willThrowException($failure);
        $mail = $this->service($transport, $this->createStub(UrlGeneratorInterface::class));

        $this->expectExceptionObject($failure);
        $mail->send('recipient@example.invalid', 'Test', 'Message');
    }

    public function testSettingsReadFailureReturnsFalseWithoutCallingTheTransport(): void
    {
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager
            ->method('getClassMetadata')
            ->willThrowException(new class extends \RuntimeException implements DatabaseException {});
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);
        $transport = $this->createMock(MailerInterface::class);
        $transport->expects(self::never())->method('send');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('La préparation d’un courriel UniShare a échoué.');
        $settings = new AdminSettings(
            new OrmStore($registry),
            'smtp://smtp.example.invalid',
            'sender@example.invalid',
            'fixture-secret',
        );
        $mail = $this->service(
            $transport,
            $this->createStub(UrlGeneratorInterface::class),
            logger: $logger,
            settings: $settings,
        );

        self::assertFalse($mail->send('recipient@example.invalid', 'Test', 'Message'));
    }

    private function service(
        MailerInterface $transport,
        UrlGeneratorInterface $router,
        string $dsn = 'smtp://smtp.example.invalid',
        ?Environment $twig = null,
        ?LoggerInterface $logger = null,
        string $projectDirectory = '',
        ?AdminSettings $settings = null,
        ?EventDispatcher $dispatcher = null,
    ): UniShareMailer {
        return new UniShareMailer(
            $transport,
            $logger ?? new NullLogger(),
            $router,
            $twig ??
                new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'), ['autoescape' => 'html']),
            'sender@example.invalid',
            $dsn,
            'https://soares.etu.mmi-unistra.fr/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1',
            'prod',
            $settings,
            $projectDirectory,
            $dispatcher ?? new EventDispatcher(),
        );
    }
}

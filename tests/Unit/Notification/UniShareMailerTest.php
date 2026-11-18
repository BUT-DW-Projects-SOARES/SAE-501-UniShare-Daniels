<?php

namespace App\Tests\Unit\Notification;

use App\Service\Notification\UniShareMailer;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Twig\Environment;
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
        }
    }

    public function testTransportFailureReturnsFalse(): void
    {
        $transport = $this->createMock(MailerInterface::class);
        $transport->method('send')->willThrowException(new TransportException('Fixture transport failure'));
        $mail = $this->service($transport, $this->createStub(UrlGeneratorInterface::class));
        self::assertFalse($mail->send('recipient@example.invalid', 'Test', 'Message'));
    }

    private function service(
        MailerInterface $transport,
        UrlGeneratorInterface $router,
        string $dsn = 'smtp://smtp.example.invalid',
    ): UniShareMailer {
        return new UniShareMailer(
            $transport,
            new NullLogger(),
            $router,
            new Environment(new FilesystemLoader(dirname(__DIR__, 3) . '/templates'), ['autoescape' => 'html']),
            'sender@example.invalid',
            $dsn,
            'https://soares.etu.mmi-unistra.fr/SAE-501-Plateforme-De-Covoiturage-Des-Enseignants-Groupe-1',
            'prod',
        );
    }
}

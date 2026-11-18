<?php

namespace App\Tests\Unit\Notification;

use App\Service\Notification\UniShareSmtpTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;

final class UniShareSmtpTransportTest extends TestCase
{
    #[DataProvider('tlsNegotiations')]
    public function testGreetingRequiresEncryptionWhenConfigured(
        bool $implicitTls,
        bool $requireTls,
        array $replies,
        bool $accepted,
    ): void {
        $stream = new class ($implicitTls, $replies) extends AbstractStream {
            public function __construct(private readonly bool $implicitTls, private array $replies) {}

            public function initialize(): void {}

            public function readLine(): string
            {
                return array_shift($this->replies) ?? '';
            }

            public function write(string $bytes, bool $debug = true): void {}

            public function disableTls(): void {}

            public function setHost(string $host): void {}

            public function setPort(int $port): void {}

            public function isTLS(): bool
            {
                return $this->implicitTls;
            }

            public function startTLS(): bool
            {
                return true;
            }

            protected function getReadConnectionDescription(): string
            {
                return 'scripted SMTP';
            }
        };
        $transport = new UniShareSmtpTransport('localhost', 25, $implicitTls, stream: $stream);
        $transport->setRequireTls($requireTls);
        if (!$accepted) {
            $this->expectException(TransportException::class);
            $this->expectExceptionMessage('chiffrement requis');
        }

        $transport->start();
        $transport->stop();
        self::assertTrue($accepted);
    }

    public static function tlsNegotiations(): iterable
    {
        $connect = "220 Ready\r\n";
        $fallback = [$connect, "500 EHLO rejected\r\n", "250 HELO accepted\r\n", "221 Closing\r\n"];
        yield 'mandatory TLS refuses plain fallback' => [false, true, $fallback, false];
        yield 'implicit TLS allows legacy greeting' => [true, true, $fallback, true];
        yield 'optional TLS allows legacy greeting' => [false, false, $fallback, true];
        yield 'mandatory STARTTLS succeeds' => [
            false,
            true,
            [$connect, "250-Ready\r\n", "250 STARTTLS\r\n", "220 Upgrade\r\n", "250 Ready\r\n", "221 Closing\r\n"],
            true,
        ];
    }
}

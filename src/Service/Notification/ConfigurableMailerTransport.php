<?php

namespace App\Service\Notification;

use App\Service\Admin\AdminSettings;
use Doctrine\DBAL\Exception as DatabaseException;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\ExceptionInterface as MailerException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/** Réutilise la connexion SMTP en conservant les événements du Mailer Symfony. */
final class ConfigurableMailerTransport implements TransportInterface
{
    private ?string $cachedDsn = null;
    private ?TransportInterface $cachedTransport = null;

    public function __construct(
        private readonly TransportInterface $defaultTransport,
        private readonly AdminSettings $settings,
        private readonly Transport $factory,
    ) {}

    public function effectiveTransport(): TransportInterface
    {
        if ($this->settings->text('mail_host') === '') {
            return $this->defaultTransport;
        }
        $dsn = $this->settings->mailerDsn();
        if ($dsn !== $this->cachedDsn) {
            $this->cachedTransport = $this->factory->fromString($dsn);
            $this->cachedDsn = $dsn;
        }

        return $this->cachedTransport;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        try {
            $transport = $this->effectiveTransport();
        } catch (DatabaseException | MailerException $error) {
            throw new MailTransportConfigurationException(
                'La configuration du transport de courriel est indisponible.',
                0,
                $error,
            );
        }

        return $transport->send($message, $envelope);
    }

    public function __toString(): string
    {
        return 'configurable://mailer';
    }
}

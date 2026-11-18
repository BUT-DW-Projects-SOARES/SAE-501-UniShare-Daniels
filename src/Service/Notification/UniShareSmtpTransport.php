<?php

namespace App\Service\Notification;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

#[Exclude]
final class UniShareSmtpTransport extends EsmtpTransport
{
    private bool $terminatorAttempted = false;
    private bool $startTlsAccepted = false;

    protected function doSend(SentMessage $message): void
    {
        $this->terminatorAttempted = false;
        try {
            parent::doSend($message);
        } catch (TransportExceptionInterface $error) {
            $code = (int) $error->getCode();
            if (
                !$this->terminatorAttempted &&
                ($code === 0 || (!($error instanceof UnexpectedResponseException) && $code >= 400 && $code < 600))
            ) {
                throw new SmtpBeforeDataEndException(
                    'La remise SMTP est interrompue avant la fin de DATA.',
                    $code,
                    $error,
                );
            }

            throw $error;
        }
    }

    public function executeCommand(string $command, array $codes): string
    {
        if (
            [250] === $codes &&
            str_starts_with($command, 'HELO ') &&
            $this->isTlsRequired() &&
            !$this->getStream()->isTLS()
        ) {
            // Symfony peut se replier sur HELO avant son contrôle TLS.
            $this->startTlsAccepted = false;
            $response = parent::executeCommand($command, $codes);
            if (!$this->startTlsAccepted) {
                throw new TransportException('Le relais SMTP ne permet pas le chiffrement requis.');
            }

            return $response;
        }

        // Le serveur ne peut accepter le courriel qu’après ce terminateur.
        if ($command === "\r\n.\r\n") {
            $this->terminatorAttempted = true;
        }

        $response = parent::executeCommand($command, $codes);
        if ($command === "STARTTLS\r\n") {
            // Symfony poursuit la négociation seulement si le chiffrement démarre.
            $this->startTlsAccepted = true;
        }

        return $response;
    }
}

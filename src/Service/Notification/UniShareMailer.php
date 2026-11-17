<?php

namespace App\Service\Notification;

use App\Service\Admin\AdminOperationException;
use App\Service\Admin\AdminSettings;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/** Unifie le modèle IUT et les liens canoniques, en exigeant un transport SMTP en production. */
final class UniShareMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly Connection $database,
        private readonly LoggerInterface $logger,
        private readonly UrlGeneratorInterface $urls,
        private readonly Environment $twig,
        #[Autowire(env: 'MAILER_FROM')] private readonly string $defaultSender,
        #[Autowire(env: 'MAILER_DSN')] private readonly string $dsn,
        #[Autowire(env: 'APP_PUBLIC_URL')] private readonly string $publicUrl,
        #[Autowire('%kernel.environment%')] private readonly string $environment,
        private readonly ?AdminSettings $settings = null,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDirectory = '',
    ) {}

    public function sender(): string
    {
        return $this->settings?->sender() ??
            ($this->database->fetchOne("SELECT valeur FROM parametre WHERE cle = 'mail_from'") ?: $this->defaultSender);
    }

    public function changeSender(string $sender): void
    {
        if (!filter_var($sender, FILTER_VALIDATE_EMAIL) || strlen($sender) > 180) {
            throw new AdminOperationException('Saisissez une adresse d’expédition valide.');
        }

        $this->database->executeStatement(
            "INSERT INTO parametre (cle, valeur) VALUES ('mail_from', ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)",
            [$sender],
        );
    }

    public function transport(): string
    {
        return (string) parse_url($this->settings?->mailerDsn() ?? $this->dsn, PHP_URL_SCHEME);
    }

    public function link(string $route, array $arguments): string
    {
        if ($this->environment !== 'prod') {
            return $this->urls->generate($route, $arguments, UrlGeneratorInterface::ABSOLUTE_URL);
        }

        $path = $this->urls->generate($route, $arguments);

        return rtrim($this->publicUrl, '/') . substr($path, strlen($this->urls->getContext()->getBaseUrl()));
    }

    public function send(
        string $recipient,
        string $subject,
        string $message,
        ?string $link = null,
        ?string $action = null,
    ): bool {
        try {
            if ($this->environment === 'prod' && !in_array($this->transport(), ['smtp', 'smtps'], true)) {
                $this->logger->warning('Le transport SMTP UniShare est indisponible.');

                return false;
            }

            $dsn = $this->settings?->mailerDsn() ?? $this->dsn;
            $mailer = $dsn === $this->dsn ? $this->mailer : new Mailer(Transport::fromDsn($dsn));
            $greeting = $this->settings?->text('mail_accueil') ?? 'Bonjour,';
            $signature = $this->settings?->text('mail_signature') ?? 'IUT de Haguenau · Université de Strasbourg';
            $color = $this->settings?->text('mail_couleur') ?? '#22398E';
            $logo = $this->settings?->text('mail_logo') ?? '';
            $platform = $this->settings?->text('platform_name') ?? 'UniShare';
            $email = (new Email())
                ->from($this->sender())
                ->to($recipient)
                ->subject($subject)
                ->text($greeting . "\n\n" . $message . ($link ? "\n\n" . $link : '') . "\n\n" . $signature);
            if ($logo === '') {
                // Le logo joint reste visible sans téléchargement d’une image distante.
                $directory = $this->projectDirectory ?: dirname(__DIR__, 3);
                $email->embedFromPath(
                    $directory . '/assets/images/favicon-unistra-32px.png',
                    'unishare-logo',
                    'image/png',
                );
                $logo = 'cid:unishare-logo';
            }
            $email->html(
                $this->twig->render(
                    'email/message.html.twig',
                    compact(
                        'subject',
                        'message',
                        'link',
                        'action',
                        'greeting',
                        'signature',
                        'color',
                        'logo',
                        'platform',
                    ),
                ),
            );
            $mailer->send($email);

            return true;
        } catch (TransportExceptionInterface | AdminOperationException) {
            $this->logger->warning('Le transport UniShare a refusé un courriel.');

            return false;
        }
    }
}

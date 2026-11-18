<?php

namespace App\Service\Notification;

use App\Service\Admin\AdminOperationException;
use App\Service\Admin\AdminSettings;
use App\Security\User;
use Doctrine\DBAL\Exception as DatabaseException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;
use Symfony\Component\Mime\Exception\RuntimeException as MimeRuntimeException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;
use Twig\Error\Error as TwigError;

/** Unifie le modèle IUT et les liens canoniques, en exigeant un transport SMTP en production. */
final class UniShareMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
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
        return $this->settings?->sender() ?? $this->defaultSender;
    }

    public function changeSender(string $sender): void
    {
        if (!filter_var($sender, FILTER_VALIDATE_EMAIL) || strlen($sender) > 180) {
            throw new AdminOperationException('Saisissez une adresse d’expédition valide.');
        }

        if ($this->settings === null) {
            throw new \LogicException('Les réglages sont requis pour modifier le courriel.');
        }
        $this->settings->save(['mail_from' => $sender]);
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
        return $this->deliver($recipient, $subject, $message, $link, $action, accountLink: false) === true;
    }

    /** Retourne null si l'acceptation SMTP n'a pas pu être déterminée. */
    public function sendAccountLink(
        string $recipient,
        string $subject,
        string $message,
        string $link,
        string $action,
    ): ?bool {
        return $this->deliver($recipient, $subject, $message, $link, $action, accountLink: true);
    }

    private function deliver(
        string $recipient,
        string $subject,
        string $message,
        ?string $link,
        ?string $action,
        bool $accountLink,
    ): ?bool {
        // Les trois adresses de démonstration ne correspondent pas à des boîtes réelles.
        if (User::isDemoAddress(mb_strtolower(trim($recipient)))) {
            return !$accountLink;
        }
        try {
            if ($this->environment === 'prod' && !in_array($this->transport(), ['smtp', 'smtps'], true)) {
                $this->logger->warning('Le transport SMTP UniShare est indisponible.');

                return false;
            }

            $email = $this->prepare($recipient, $subject, $message, $link, $action);
        } catch (MimeException | TwigError | AdminOperationException | DatabaseException) {
            $this->logger->warning('La préparation d’un courriel UniShare a échoué.');

            return false;
        }
        try {
            $this->mailer->send($email);

            return true;
        } catch (MailTransportConfigurationException | AdminOperationException) {
            $this->logger->warning('Le transport UniShare a refusé un courriel.');

            return false;
        } catch (TransportExceptionInterface $error) {
            $code = (int) $error->getCode();
            $refused = $error instanceof UnexpectedResponseException && $code >= 400 && $code < 600;
            if ($accountLink && !$refused) {
                $this->logger->warning('L’acceptation SMTP d’un lien de compte reste indéterminée.');

                return null;
            }
            $this->logger->warning('Le transport UniShare a refusé un courriel.');

            return false;
        }
    }

    private function prepare(string $recipient, string $subject, string $message, ?string $link, ?string $action): Email
    {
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
            // Charge la pièce jointe avant tout appel au transport.
            $directory = $this->projectDirectory ?: dirname(__DIR__, 3);
            $image = @file_get_contents($directory . '/assets/images/favicon-unistra-32px.png');
            if ($image === false) {
                throw new MimeRuntimeException('Le logo UniShare est illisible.');
            }
            $email->embed($image, 'unishare-logo', 'image/png');
            $logo = 'cid:unishare-logo';
        }

        return $email->html(
            $this->twig->render(
                'email/message.html.twig',
                compact('subject', 'message', 'link', 'action', 'greeting', 'signature', 'color', 'logo', 'platform'),
            ),
        );
    }
}

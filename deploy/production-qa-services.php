<?php

use App\Security\User;
use App\Service\Ade\CalendarImport;
use App\Service\Admin\AdminSettings;
use App\Service\Covoiturage\RideService;
use App\Service\Notification\ConfigurableMailerTransport;
use App\Service\Notification\NotificationService;
use App\Service\Notification\PushConfiguration;
use App\Service\Notification\PushService;
use App\Service\Notification\RideMailQueue;
use App\Service\Notification\UniShareMailer;
use App\Service\Persistence\OrmStore;
use App\Service\Security\AccountProfile;
use App\Service\Security\AccountTokenFinalization;
use App\Service\Security\PasswordReset;
use App\Service\Security\RegistrationService;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

return static function (
    ContainerInterface $container,
    callable $env,
    Transport $transportFactory,
    ?EventDispatcherInterface $dispatcher = null,
): array {
    $orm = new OrmStore($container->get('doctrine'));
    $projectDirectory = $container->getParameter('kernel.project_dir');
    $publicUrl = $env('APP_PUBLIC_URL');
    $dsn = $env('MAILER_DSN');
    $sender = $env('MAILER_FROM');
    $adeKey = $env('ADE_LINK_KEY');
    $settings = new AdminSettings($orm, $dsn, $sender, $adeKey);
    $transport = new ConfigurableMailerTransport($transportFactory->fromString($dsn), $settings, $transportFactory);
    $logger = new NullLogger();
    $mailer = new UniShareMailer(
        new Mailer($transport),
        $logger,
        $container->get('router'),
        new Environment(new FilesystemLoader($projectDirectory . '/templates'), ['autoescape' => 'html']),
        $sender,
        $dsn,
        $publicUrl,
        $container->getParameter('kernel.environment'),
        $settings,
        $projectDirectory,
        $dispatcher,
    );
    $hashers = new PasswordHasherFactory([User::class => ['algorithm' => 'auto']]);
    $pushConfiguration = new PushConfiguration(
        $projectDirectory,
        $env('PUSH_VAPID_SUBJECT') ?: $container->getParameter('push_vapid_subject'),
        $publicUrl,
    );
    $notifications = new NotificationService($orm, new PushService($orm, $pushConfiguration));
    $rides = new RideService($orm, $notifications);
    $rideMails = new RideMailQueue($orm, $mailer);
    $profile = new AccountProfile($orm, $hashers, $mailer, $settings);
    $finalization = new AccountTokenFinalization(
        $orm,
        $logger,
        $container->getParameter('account_token_receipt_directory'),
    );
    $registration = new RegistrationService($orm, $hashers, $mailer, $settings, $finalization);
    $reset = new PasswordReset($orm, $mailer, $hashers, $settings, $finalization);
    $calendar = new CalendarImport($orm, $adeKey);

    return compact(
        'orm',
        'settings',
        'mailer',
        'pushConfiguration',
        'notifications',
        'rides',
        'rideMails',
        'profile',
        'registration',
        'reset',
        'calendar',
    );
};

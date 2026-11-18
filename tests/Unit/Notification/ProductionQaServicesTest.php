<?php

namespace App\Tests\Unit\Notification;

use App\Service\Security\PasswordReset;
use App\Service\Security\RegistrationService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class ProductionQaServicesTest extends TestCase
{
    public function testProductionRecipeCanBeBuiltWithoutDatabaseQueriesOrTransportDelivery(): void
    {
        $projectDirectory = dirname(__DIR__, 3);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('executeQuery');
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);
        $container = new Container();
        $container->set('doctrine', $registry);
        $container->set('router', $this->createStub(UrlGeneratorInterface::class));
        $container->setParameter('kernel.project_dir', $projectDirectory);
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('account_token_receipt_directory', $projectDirectory . '/var/token-outcomes/test');
        $container->setParameter('push_vapid_subject', 'mailto:sender@example.invalid');

        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::never())->method('send');
        $smtpFactory = $this->createMock(TransportFactoryInterface::class);
        $smtpFactory->method('supports')->willReturn(true);
        $smtpFactory->expects(self::once())->method('create')->willReturn($transport);
        $environment = [
            'APP_PUBLIC_URL' => 'https://example.invalid',
            'MAILER_DSN' => 'smtp://smtp.example.invalid',
            'MAILER_FROM' => 'sender@example.invalid',
            'ADE_LINK_KEY' => 'fixture-secret',
        ];

        $buildServices = require $projectDirectory . '/deploy/production-qa-services.php';
        $services = $buildServices(
            $container,
            static fn(string $name): string => $environment[$name] ?? '',
            new Transport([$smtpFactory]),
        );

        self::assertInstanceOf(RegistrationService::class, $services['registration']);
        self::assertInstanceOf(PasswordReset::class, $services['reset']);
    }
}

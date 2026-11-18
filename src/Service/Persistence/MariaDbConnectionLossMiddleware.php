<?php

namespace App\Service\Persistence;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\API\ExceptionConverter;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Query;

#[AsMiddleware(connections: ['default'])]
final class MariaDbConnectionLossMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new class ($driver) extends AbstractDriverMiddleware {
            public function getExceptionConverter(): ExceptionConverter
            {
                return new class (parent::getExceptionConverter()) implements ExceptionConverter {
                    public function __construct(private readonly ExceptionConverter $default) {}

                    public function convert(Exception $exception, ?Query $query): DriverException
                    {
                        // DBAL doit identifier une session perdue avant de décider du rollback.
                        return match ((string) $exception->getCode()) {
                            '1927', '2013' => new ConnectionLost($exception, $query),
                            default => $this->default->convert($exception, $query),
                        };
                    }
                };
            }
        };
    }
}

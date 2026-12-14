<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Fixtures;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use SensitiveParameter;

/**
 * Like dama/doctrine-test-bundle: every connection opens a driver transaction DBAL does not know about, and DBAL's
 * outermost begin / commit / rollback become a savepoint, its release and a rollback to it.
 */
final class KeepOpenTransactionMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                    public function __construct(Connection $wrapped)
                    {
                        parent::__construct($wrapped);
                        parent::beginTransaction();
                    }

                    public function beginTransaction(): void
                    {
                        parent::exec('SAVEPOINT keep_open');
                    }

                    public function commit(): void
                    {
                        parent::exec('RELEASE SAVEPOINT keep_open');
                    }

                    public function rollBack(): void
                    {
                        parent::exec('ROLLBACK TO SAVEPOINT keep_open');
                    }
                };
            }
        };
    }
}

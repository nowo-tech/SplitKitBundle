<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\Database;

use Closure;
use Doctrine\DBAL\Connection;
use Nowo\SplitKitBundle\Domain\Config\SplitKitSettings;
use Nowo\SplitKitBundle\Domain\Port\CurrencyExponentProviderInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitActorResolverInterface;
use Nowo\SplitKitBundle\Tests\Fixtures\Harness;
use Nowo\SplitKitBundle\Tests\Unit\Application\QueriesAndMaintenanceTest;

/**
 * Every {@see QueriesAndMaintenanceTest} again on the DBAL store and the real write unit (SQLite, or the CI database).
 */
final class DbalQueriesAndMaintenanceTest extends QueriesAndMaintenanceTest
{
    /** @var list<Connection> */
    private array $connections = [];

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
    }

    protected function harness(SplitKitSettings $settings = new SplitKitSettings(), ?CurrencyExponentProviderInterface $exponents = null, ?Closure $wrapWriter = null, ?SplitActorResolverInterface $actors = null): Harness
    {
        $harness = Harness::database($settings, $wrapWriter, $exponents, $actors);
        if ($harness->connection instanceof Connection) {
            $this->connections[] = $harness->connection;
        }

        return $harness;
    }
}

<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Unit\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitBoundaryListener;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitQueue;
use Nowo\SplitKitBundle\Infrastructure\Dbal\DbalWriteRunner;
use Nowo\SplitKitBundle\Tests\Fixtures\RecordingLogger;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The after-commit queue, its boundary listener and the write runner's isolation and hand-over branches (QSA-1, QSA-3).
 */
final class AfterCommitTest extends TestCase
{
    #[Test]
    public function heldWorkRunsAtTheCommitAndAFailureIsLogged(): void
    {
        $logger = new RecordingLogger();
        $queue  = new AfterCommitQueue($logger);
        $native = new stdClass();
        $ran    = [];
        $queue->hold($native, static function (): never {
            throw new RuntimeException('listener down');
        });
        $queue->hold($native, static function () use (&$ran): void {
            $ran[] = 'second';
        });
        $queue->committed($native);

        self::assertSame(['second'], $ran);
        self::assertSame('Split kit after-commit work failed after the host transaction committed.', $logger->last()['message']);
        self::assertSame(0, $queue->heldCount());
    }

    #[Test]
    public function theMainRequestEndDropsHeldWorkButASubRequestDoesNot(): void
    {
        $queue    = new AfterCommitQueue();
        $listener = new AfterCommitBoundaryListener($queue);
        $kernel   = $this->createStub(HttpKernelInterface::class);
        $queue->hold(new stdClass(), static function (): void {
        });
        $native = new stdClass();
        $queue->hold($native, static function (): void {
        });

        $listener->onFinishRequest(new FinishRequestEvent($kernel, new Request(), HttpKernelInterface::SUB_REQUEST));
        self::assertSame(1, $queue->heldCount());
        $listener->onFinishRequest(new FinishRequestEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST));
        self::assertSame(0, $queue->heldCount());
    }

    #[Test]
    public function ownUnitsRunAtReadCommittedOnMySqlOnly(): void
    {
        $statements       = [];
        $nestedStatements = [];
        $pgStatements     = [];
        $mysql            = $this->connection(new MySQLPlatform(), false, $statements);
        $this->runner($mysql)->write(static fn (): int => 1);
        self::assertSame(['SET TRANSACTION ISOLATION LEVEL READ COMMITTED'], $statements);

        $nested = $this->connection(new MySQLPlatform(), true, $nestedStatements);
        $this->runner($nested)->write(static fn (): int => 1);
        self::assertSame([], $nestedStatements);

        $postgres = $this->connection(new PostgreSQLPlatform(), false, $pgStatements);
        $this->runner($postgres)->write(static fn (): int => 1);
        self::assertSame([], $pgStatements);
    }

    #[Test]
    public function afterCommitRunsAtOnceWithoutAnObservedHostTransaction(): void
    {
        $ran  = 0;
        $work = static function () use (&$ran): void {
            ++$ran;
        };
        // No transaction open.
        $this->runner($this->connection(new MySQLPlatform(), false), new AfterCommitQueue())->afterCommit($work);
        // A host transaction, but no queue.
        $this->runner($this->connection(new MySQLPlatform(), true))->afterCommit($work);
        // A host transaction on a connection the middleware never saw.
        $queue = new AfterCommitQueue();
        $this->runner($this->connection(new MySQLPlatform(), true), $queue)->afterCommit($work);

        self::assertSame(3, $ran);
        self::assertSame(0, $queue->heldCount());
    }

    private function runner(Connection $connection, ?AfterCommitQueue $queue = null): DbalWriteRunner
    {
        $unit = new class implements WriteUnitInterface {
            public function run(callable $work): mixed
            {
                return $work(1, null);
            }
        };
        $transactions = new class implements TransactionRunnerInterface {
            public function run(callable $operation): mixed
            {
                return $operation();
            }
        };

        return new DbalWriteRunner($unit, $transactions, $connection, $queue);
    }

    /**
     * @param array<mixed> $statements
     *
     * @param-out list<string> $statements
     */
    private function connection(MySQLPlatform|PostgreSQLPlatform $platform, bool $inTransaction, array &$statements = []): Connection
    {
        $statements = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('isTransactionActive')->willReturn($inTransaction);
        $connection->method('getNativeConnection')->willReturn(new stdClass());
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$statements): int {
            $statements[] = $sql;

            return 0;
        });

        return $connection;
    }
}

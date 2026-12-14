<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Unit\Infrastructure;

use ArrayObject;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use LogicException;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitBoundaryListener;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitQueue;
use Nowo\SplitKitBundle\Infrastructure\Dbal\DbalWriteRunner;
use Nowo\SplitKitBundle\Tests\Fixtures\RecordingLogger;
use Nowo\TransactionContract\TransactionRunnerInterface;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitInterface;
use PDO;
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
    public function committedWorkRunsOnlyOnceTheConnectionIsBackAtLevelZero(): void
    {
        $logger = new RecordingLogger();
        $queue  = new AfterCommitQueue($logger);
        $native = new stdClass();
        /** @var ArrayObject<string, int> $state */
        $state      = new ArrayObject(['level' => 1]);
        $connection = $this->createMock(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturnCallback(static fn (): int => (int) $state['level']);
        $connection->method('isTransactionActive')->willReturnCallback(static fn (): bool => $state['level'] > 0);
        /** @var ArrayObject<int, string> $ran */
        $ran = new ArrayObject();
        $queue->hold($native, $connection, static function (): never {
            throw new RuntimeException('listener down');
        });
        $queue->hold($native, $connection, static function () use ($ran): void {
            $ran[] = 'second';
        });

        self::assertSame(0, $queue->drain());
        // The driver COMMIT: DBAL still reports level 1 until it returns, so nothing may run (QSA-v-1).
        $queue->committed($native);
        self::assertSame(0, $queue->drain());
        self::assertSame([], $ran->getArrayCopy());
        self::assertSame(2, $queue->heldCount());

        $state['level'] = 0;
        self::assertSame(2, $queue->drain());
        self::assertSame(['second'], $ran->getArrayCopy());
        self::assertSame('Split kit after-commit work failed after the host transaction committed.', $logger->last()['message']);
        self::assertSame(0, $queue->heldCount());
    }

    #[Test]
    public function aRollbackDropsPendingWorkAndTheBoundaryRunsCommittedWork(): void
    {
        $queue      = new AfterCommitQueue();
        $listener   = new AfterCommitBoundaryListener($queue);
        $kernel     = $this->createStub(HttpKernelInterface::class);
        $connection = $this->connection(new MySQLPlatform(), false);
        $rolled     = new stdClass();
        $done       = new stdClass();
        /** @var ArrayObject<int, string> $ran */
        $ran = new ArrayObject();
        $queue->hold($rolled, $connection, static function () use ($ran): void {
            $ran[] = 'rolled back';
        });
        $queue->rolledBack($rolled);
        $queue->hold($done, $connection, static function () use ($ran): void {
            $ran[] = 'committed';
        });
        $queue->committed($done);

        $listener->onFinishRequest(new FinishRequestEvent($kernel, new Request(), HttpKernelInterface::SUB_REQUEST));
        self::assertSame([], $ran->getArrayCopy());
        $listener->onFinishRequest(new FinishRequestEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST));
        self::assertSame(['committed'], $ran->getArrayCopy());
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
    public function aDriverTransactionDbalDoesNotCountRunsTheUnitOneLevelDeeper(): void
    {
        // PDO reports the open transaction: no SET TRANSACTION at all.
        $pdo = new PDO('sqlite::memory:');
        $pdo->beginTransaction();
        $statements = [];
        /** @var ArrayObject<int, int> $depths */
        $depths = new ArrayObject();
        $this->runner($this->connection(new MySQLPlatform(), false, $statements, $pdo), null, $depths)->write(static fn (): int => 1);
        self::assertSame([], $statements);
        self::assertSame([1, 2], $depths->getArrayCopy());

        // A PDO connection without a transaction keeps the READ COMMITTED path.
        /** @var ArrayObject<int, int> $depths */
        $depths = new ArrayObject();
        $this->runner($this->connection(new MySQLPlatform(), false, $statements, new PDO('sqlite::memory:')), null, $depths)->write(static fn (): int => 1);
        self::assertSame(['SET TRANSACTION ISOLATION LEVEL READ COMMITTED'], $statements);
        self::assertSame([1], $depths->getArrayCopy());
    }

    #[Test]
    public function error1568OnADriverThatCannotReportItRefusesTheWrite(): void
    {
        // Not PDO (mysqli): DBAL's START TRANSACTION would implicitly commit the foreign transaction (QSA-2-L1).
        $statements = [];
        $refused    = $this->connection(new MySQLPlatform(), false, $statements, null, self::driverException(1568));
        /** @var ArrayObject<int, int> $depths */
        $depths = new ArrayObject();
        try {
            $this->runner($refused, null, $depths)->write(static fn (): int => 7);
            self::fail('A foreign transaction was accepted.');
        } catch (LogicException $e) {
            self::assertStringContainsString('MySQL error 1568', $e->getMessage());
            self::assertInstanceOf(DriverException::class, $e->getPrevious());
        }
        self::assertSame([], $depths->getArrayCopy());
    }

    #[Test]
    public function anyOtherFailureOfSetTransactionIsThrown(): void
    {
        $statements = [];
        $failing    = $this->connection(new MySQLPlatform(), false, $statements, null, self::driverException(2006));

        $this->expectException(DriverException::class);
        $this->runner($failing)->write(static fn (): int => 1);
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

    /**
     * @param ArrayObject<int, int>|null $depths receives the nesting depth of every transaction run
     */
    private function runner(Connection $connection, ?AfterCommitQueue $queue = null, ?ArrayObject $depths = null): DbalWriteRunner
    {
        $unit = new class implements WriteUnitInterface {
            public function run(callable $work): mixed
            {
                return $work(1, null);
            }
        };
        $transactions = new class($depths ?? new ArrayObject()) implements TransactionRunnerInterface {
            private int $depth = 0;

            /**
             * @param ArrayObject<int, int> $runs
             */
            public function __construct(private readonly ArrayObject $runs)
            {
            }

            public function run(callable $operation): mixed
            {
                $this->runs[] = ++$this->depth;
                try {
                    return $operation();
                } finally {
                    --$this->depth;
                }
            }
        };

        return new DbalWriteRunner($unit, $transactions, $connection, $queue);
    }

    /**
     * @param array<mixed> $statements
     *
     * @param-out list<string> $statements
     */
    private function connection(MySQLPlatform|PostgreSQLPlatform $platform, bool $inTransaction, array &$statements = [], ?object $native = null, ?DriverException $failure = null): Connection
    {
        $statements = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('isTransactionActive')->willReturn($inTransaction);
        $connection->method('getNativeConnection')->willReturn($native ?? new stdClass());
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql) use (&$statements, $failure): int {
            if ($failure instanceof DriverException) {
                throw $failure;
            }
            $statements[] = $sql;

            return 0;
        });

        return $connection;
    }

    private static function driverException(int $code): DriverException
    {
        return new DriverException(new class('Refused.', 'HY000', $code) extends AbstractException {
        }, null);
    }
}

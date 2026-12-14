<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Unit\Infrastructure;

use ArrayObject;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitConnection;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitQueue;
use Nowo\SplitKitBundle\Tests\Fixtures\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * Savepoints of the after-commit queue (QDA-v-1 class) and committed work that survives a reconnect (QSA-v2-1).
 */
final class SavepointTrackingTest extends TestCase
{
    /** @var ArrayObject<int, string> */
    private ArrayObject $ran;

    protected function setUp(): void
    {
        $this->ran = new ArrayObject();
    }

    #[Test]
    public function aRollbackToASavepointDropsOnlyTheWorkHeldSinceIt(): void
    {
        $queue  = new AfterCommitQueue();
        $native = new stdClass();
        $this->hold($queue, $native, 'before');
        $queue->savepointSet($native, 'outer');
        $this->hold($queue, $native, 'outer');
        $queue->savepointSet($native, 'inner');
        $this->hold($queue, $native, 'inner');
        $queue->rolledBackToSavepoint($native, 'outer');
        self::assertSame(1, $queue->heldCount());
        // The savepoint stays after ROLLBACK TO: work held again since it goes on a second rollback to it.
        $this->hold($queue, $native, 'again');
        $queue->rolledBackToSavepoint($native, 'outer');
        // The inner savepoint is gone: a rollback to it drops nothing.
        $this->hold($queue, $native, 'kept');
        $queue->rolledBackToSavepoint($native, 'inner');
        $queue->committed($native);
        $queue->drain();

        self::assertSame(['before', 'kept'], $this->ran->getArrayCopy());
    }

    #[Test]
    public function aReleasedSavepointHandsItsWorkToTheEnclosingLevel(): void
    {
        $queue  = new AfterCommitQueue();
        $native = new stdClass();
        $queue->savepointSet($native, 'host');
        $queue->savepointSet($native, 'unit');
        $this->hold($queue, $native, 'unit');
        $queue->savepointReleased($native, 'unit');
        $queue->savepointReleased($native, 'unknown');
        // The same name again (DBAL reuses its level names): the newest one is the one rolled back.
        $queue->savepointSet($native, 'unit');
        $this->hold($queue, $native, 'rolled back');
        $queue->rolledBackToSavepoint($native, 'unit');
        $queue->committed($native);
        $queue->drain();
        self::assertSame(['unit'], $this->ran->getArrayCopy());

        // The host's savepoint, released last, keeps everything; a rollback of the whole transaction drops it.
        $queue->savepointSet($native, 'host');
        $this->hold($queue, $native, 'dropped');
        $queue->savepointReleased($native, 'host');
        $queue->rolledBack($native);
        self::assertSame(0, $queue->heldCount());
    }

    #[Test]
    public function aResetKeepsTheSavepointsOfAnOpenTransactionWithoutWork(): void
    {
        $logger = new RecordingLogger();
        $queue  = new AfterCommitQueue($logger);
        $native = new stdClass();
        $this->hold($queue, $native, 'dropped at the boundary');
        $queue->savepointSet($native, 'host');
        $queue->reset();
        self::assertSame(1, $logger->last()['context']['count'] ?? null);
        $this->hold($queue, $native, 'after the boundary');
        $queue->rolledBackToSavepoint($native, 'host');

        self::assertSame(0, $queue->heldCount());
    }

    #[Test]
    public function committedWorkIsKeptByTheDbalConnection(): void
    {
        $queue      = new AfterCommitQueue();
        $native     = new stdClass();
        $connection = $this->idle();
        $queue->hold($native, $connection, $this->item('first'));
        $queue->committed($native);
        $queue->hold($native, $connection, $this->item('second'));
        $queue->committed($native);
        // The native connection goes away (close, reconnect): the committed work stays.
        unset($native);
        gc_collect_cycles();
        self::assertSame(2, $queue->heldCount());

        self::assertSame(2, $queue->drain());
        self::assertSame(['first', 'second'], $this->ran->getArrayCopy());
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function statements(): iterable
    {
        yield 'DBAL' => ['SAVEPOINT DOCTRINE_2', 'ROLLBACK TO SAVEPOINT DOCTRINE_2'];
        yield 'unquoted, any case' => ['savepoint Host_Part', 'rollback work to host_part;'];
        yield 'double-quoted, same case' => ['savepoint "Host_Part"', 'rollback to savepoint "Host_Part"'];
        yield 'MySQL back-ticks' => ['SAVEPOINT `p1`', '  ROLLBACK TO p1'];
    }

    #[Test]
    #[DataProvider('statements')]
    public function theDriverConnectionReportsSavepointStatements(string $set, string $rollback): void
    {
        $queue                 = new AfterCommitQueue();
        [$connection, $native] = $this->driver($queue);
        $this->hold($queue, $native, 'before');
        self::assertSame(0, $connection->exec($set));
        $this->hold($queue, $native, 'inside');
        self::assertSame(0, $connection->exec($rollback));
        self::assertSame(0, $connection->exec('UPDATE t SET a = 1'));
        $connection->commit();
        $queue->drain();

        self::assertSame(['before'], $this->ran->getArrayCopy());
    }

    #[Test]
    public function aReleaseIsReportedAndAFailedRollbackToASavepointStillDropsItsWork(): void
    {
        $queue                 = new AfterCommitQueue();
        [$connection, $native] = $this->driver($queue, 'ROLLBACK TO SAVEPOINT DOCTRINE_3');
        $connection->exec('SAVEPOINT DOCTRINE_2');
        $this->hold($queue, $native, 'released');
        $connection->exec('RELEASE SAVEPOINT DOCTRINE_2');
        $connection->exec('SAVEPOINT DOCTRINE_3');
        $this->hold($queue, $native, 'dropped');
        try {
            $connection->exec('ROLLBACK TO SAVEPOINT DOCTRINE_3');
            self::fail('The failure was swallowed.');
        } catch (RuntimeException) {
        }
        $connection->commit();
        $queue->drain();

        self::assertSame(['released'], $this->ran->getArrayCopy());
    }

    #[Test]
    public function doubleQuotedNamesKeepTheirCase(): void
    {
        // QSA-2-I1: "A" and "a" are two savepoints on PostgreSQL; rolling back to "A" undoes both units.
        $queue                 = new AfterCommitQueue();
        [$connection, $native] = $this->driver($queue);
        $connection->exec('SAVEPOINT "A"');
        $this->hold($queue, $native, 'first unit');
        $connection->exec('SAVEPOINT "a"');
        $this->hold($queue, $native, 'second unit');
        $connection->exec('ROLLBACK TO SAVEPOINT "A"');
        $connection->commit();
        $queue->drain();

        self::assertSame([], $this->ran->getArrayCopy());
    }

    #[Test]
    public function aSavepointSetAgainReplacesTheOldOne(): void
    {
        // QSA-2-I2: MySQL deletes a savepoint set again under the same name; once the new one is released, a rollback
        // to that name (an error on MySQL) must not drop the work held after the old one.
        $queue  = new AfterCommitQueue();
        $native = new stdClass();
        $queue->savepointSet($native, 'p');
        $this->hold($queue, $native, 'first');
        $queue->savepointSet($native, 'p');
        $this->hold($queue, $native, 'second');
        $queue->savepointReleased($native, 'p');
        $queue->rolledBackToSavepoint($native, 'p');
        $queue->committed($native);
        $queue->drain();

        self::assertSame(['first', 'second'], $this->ran->getArrayCopy());
    }

    private function hold(AfterCommitQueue $queue, object $native, string $label): void
    {
        $queue->hold($native, $this->idle(), $this->item($label));
    }

    /**
     * @return Closure(): void
     */
    private function item(string $label): Closure
    {
        $ran = $this->ran;

        return static function () use ($ran, $label): void {
            $ran[] = $label;
        };
    }

    private function idle(): Connection
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getTransactionNestingLevel')->willReturn(0);
        $connection->method('isTransactionActive')->willReturn(false);

        return $connection;
    }

    /**
     * @return array{0: AfterCommitConnection, 1: object}
     */
    private function driver(AfterCommitQueue $queue, ?string $failing = null): array
    {
        $native = new stdClass();
        $driver = $this->createStub(DriverConnection::class);
        $driver->method('getNativeConnection')->willReturn($native);
        $driver->method('exec')->willReturnCallback(static function (string $sql) use ($failing): int {
            if ($sql === $failing) {
                throw new RuntimeException('Savepoint does not exist.');
            }

            return 0;
        });

        return [new AfterCommitConnection($driver, $queue), $native];
    }
}

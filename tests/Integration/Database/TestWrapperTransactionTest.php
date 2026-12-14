<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Connection;
use Nowo\SplitKitBundle\Application\Input\SettlementInput;
use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitQueue;
use Nowo\SplitKitBundle\Tests\Fixtures\Harness;
use Nowo\SplitKitBundle\Tests\Fixtures\KeepOpenTransactionMiddleware;
use Nowo\SplitKitBundle\Tests\Fixtures\RecordingLogger;
use Nowo\SplitKitBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function count;

/**
 * A test wrapper that keeps a driver transaction open (dama/doctrine-test-bundle): DBAL sees no transaction, MySQL
 * would answer error 1568 to `SET TRANSACTION`. The write units run one level deeper, with locking reads, and the
 * after-commit work runs once DBAL is back at level 0.
 */
final class TestWrapperTransactionTest extends TestCase
{
    private ?Connection $connection = null;

    protected function tearDown(): void
    {
        $this->connection?->close();
    }

    #[Test]
    public function writesWorkInsideADriverTransactionDbalDoesNotCount(): void
    {
        [$setup] = TestDatabase::fresh();
        $setup->close();
        $queue            = new AfterCommitQueue(new RecordingLogger());
        $this->connection = TestDatabase::connection($queue, new KeepOpenTransactionMiddleware());
        $h                = Harness::onConnection($this->connection, afterCommit: $queue);

        $ref    = $h->trip();
        $events = count($h->events->events);
        $h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $h->ops->recordSettlement($ref, new SettlementInput(new MemberRef('bob'), new MemberRef('alice'), 100), new IdempotencyKey('k1'), Harness::as('bob'));

        self::assertSame(['alice' => 100, 'bob' => 0, 'carol' => -100], $h->nets($ref));
        self::assertGreaterThan($events, count($h->events->events), 'Events wait for nothing: DBAL is back at level 0.');
        self::assertSame(0, $queue->heldCount());
        self::assertSame(0, $this->connection->getTransactionNestingLevel());
    }
}

<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Connection;
use Nowo\SplitKitBundle\Application\Input\SettlementInput;
use Nowo\SplitKitBundle\Domain\Exception\SettlementExceedsPendingException;
use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Tests\Fixtures\Harness;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A host that calls the bundle inside its own transaction on the same connection (contract section 9.1): the write
 * unit runs once as a nested level (savepoint); the host's rollback undoes it; a refused operation rolls back to its
 * savepoint only and leaves the host transaction usable, at the same nesting level.
 */
final class HostTransactionTest extends TestCase
{
    private Harness $h;

    protected function setUp(): void
    {
        $this->h = Harness::database();
    }

    protected function tearDown(): void
    {
        $connection = $this->h->connection;
        if ($connection instanceof Connection) {
            while ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $connection->close();
        }
    }

    #[Test]
    public function theHostRollbackUndoesTheUnit(): void
    {
        $connection = $this->connection();
        $ref        = $this->h->trip();
        $connection->beginTransaction();
        $this->h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        self::assertSame(1, $connection->getTransactionNestingLevel());
        $connection->rollBack();

        self::assertSame(['alice' => 0, 'bob' => 0, 'carol' => 0], $this->h->nets($ref));
        self::assertSame([], $this->h->queries->expenses($ref, null, 10, Harness::as('alice'))->items);
    }

    #[Test]
    public function aRefusedOperationLeavesTheHostTransactionUsable(): void
    {
        $connection = $this->connection();
        $ref        = $this->h->trip();
        $connection->beginTransaction();
        $this->h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        try {
            $this->h->ops->recordSettlement($ref, new SettlementInput(new MemberRef('bob'), new MemberRef('alice'), 101), new IdempotencyKey('k1'), Harness::as('bob'));
            self::fail('Over-settlement accepted.');
        } catch (SettlementExceedsPendingException $e) {
            self::assertSame(100, $e->pendingMinor);
        }
        self::assertTrue($connection->isTransactionActive());
        self::assertSame(1, $connection->getTransactionNestingLevel());
        $this->h->ops->recordSettlement($ref, new SettlementInput(new MemberRef('bob'), new MemberRef('alice'), 100), new IdempotencyKey('k2'), Harness::as('bob'));
        $connection->commit();

        self::assertSame(['alice' => 100, 'bob' => 0, 'carol' => -100], $this->h->nets($ref));
        self::assertSame(1, $this->h->idempotencyCount());
    }

    private function connection(): Connection
    {
        self::assertInstanceOf(Connection::class, $this->h->connection);

        return $this->h->connection;
    }
}

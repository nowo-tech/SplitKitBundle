<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Connection;
use Nowo\SplitKitBundle\Application\Input\SettlementInput;
use Nowo\SplitKitBundle\Application\View\OperationResult;
use Nowo\SplitKitBundle\Domain\Exception\SettlementExceedsPendingException;
use Nowo\SplitKitBundle\Domain\Exception\StaleRevisionException;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\ExpenseId;
use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Event\SplitAccessCheckEvent;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Event\SplitKitEvents;
use Nowo\SplitKitBundle\Tests\Fixtures\Harness;
use Nowo\SplitKitBundle\Tests\Support\TestDatabase;
use Nowo\TransactionContract\ConcurrencyConflict;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * REQ-RUNTIME-003 with two connections on a real database (MySQL 8.4 / 9.x, MariaDB, PostgreSQL; skipped on SQLite,
 * whose write transaction locks the whole file). Connection A holds its unit open inside a host transaction; B races
 * it. P-05: one settlement of the full pending amount wins, the other gets SPLIT_007; the ledger lock makes B wait,
 * replay and give up with CONFLICT_001 while A holds it; locking reads stay correct inside a host transaction that
 * read before (REPEATABLE READ snapshot); the same idempotency key twice gives one row; a correction race on the same
 * expected revision gives SPLIT_005; a writer of another ledger never waits for an open unit (no gap locks, own
 * units at READ COMMITTED on MySQL / MariaDB). Both connections stay usable.
 */
final class ConcurrencyTest extends TestCase
{
    private Harness $a;

    private Harness $b;

    private LedgerRef $ref;

    protected function setUp(): void
    {
        if (!TestDatabase::isServer()) {
            self::markTestSkipped('Two-connection race tests need MySQL, MariaDB or PostgreSQL (CI "Databases" job).');
        }
        $this->a = Harness::database();
        $other   = TestDatabase::connection();
        TestDatabase::shortLockWait($other);
        $this->b   = Harness::onConnection($other, firstId: 100000);
        $this->ref = $this->a->trip();
        $this->a->expense($this->ref, 'alice', 300, 'alice', 'bob', 'carol');
    }

    protected function tearDown(): void
    {
        foreach ([$this->a ?? null, $this->b ?? null] as $harness) {
            $connection = $harness?->connection;
            if ($connection instanceof Connection) {
                while ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
                $connection->close();
            }
        }
    }

    #[Test]
    public function twoFullSettlementsAtOnceRecordOne(): void
    {
        $a = $this->connection($this->a);
        $a->beginTransaction();
        $this->settle($this->a, 100, 'a');
        try {
            $this->settle($this->b, 100, 'b');
            self::fail('B wrote while A held the ledger lock.');
        } catch (ConcurrencyConflict $e) {
            self::assertFalse($e->committed);
        }
        $a->commit();
        try {
            $this->settle($this->b, 100, 'b');
            self::fail('Second full settlement accepted.');
        } catch (SettlementExceedsPendingException $e) {
            self::assertSame(0, $e->pendingMinor);
        }
        self::assertSame(['alice' => 100, 'bob' => 0, 'carol' => -100], $this->b->nets($this->ref));
        self::assertCount(1, $this->b->queries->settlements($this->ref, null, 10, Harness::as('bob'))->items);
    }

    #[Test]
    public function lockingReadsSeeCommittedWritesInsideAnOlderSnapshot(): void
    {
        $b = $this->connection($this->b);
        $b->beginTransaction();
        self::assertSame(-100, $this->b->nets($this->ref)['bob']);
        $this->settle($this->a, 100, 'a');
        try {
            $this->settle($this->b, 100, 'b');
            self::fail('A stale snapshot let a second full settlement through.');
        } catch (SettlementExceedsPendingException $e) {
            self::assertSame(0, $e->pendingMinor);
        }
        $b->rollBack();
        self::assertSame(['alice' => 100, 'bob' => 0, 'carol' => -100], $this->a->nets($this->ref));
    }

    #[Test]
    public function theSameKeyTwiceRecordsOnce(): void
    {
        $a = $this->connection($this->a);
        $a->beginTransaction();
        $first = $this->settle($this->a, 60, 'same')->id;
        try {
            $this->settle($this->b, 60, 'same');
            self::fail('B wrote while A held the ledger lock.');
        } catch (ConcurrencyConflict) {
        }
        $a->commit();
        $again = $this->settle($this->b, 60, 'same');
        self::assertSame($first, $again->id);
        self::assertTrue($again->replayed);
        self::assertSame(1, $this->a->idempotencyCount());
        self::assertSame(-40, $this->a->nets($this->ref)['bob']);
    }

    #[Test]
    public function aCorrectionRaceHasOneWinner(): void
    {
        $id = new ExpenseId($this->a->queries->expenses($this->ref, null, 1, Harness::as('alice'))->items[0]->id);
        $this->a->ops->correctExpense($this->ref, $id, 1, Harness::equal('alice', 600, 'alice', 'bob', 'carol'), null, null, Harness::as('alice'));
        try {
            $this->b->ops->correctExpense($this->ref, $id, 1, Harness::equal('alice', 900, 'alice', 'bob', 'carol'), null, null, Harness::as('alice'));
            self::fail('Stale correction accepted.');
        } catch (StaleRevisionException $e) {
            self::assertSame(['currentRevision' => 2], $e->parameters());
        }
        self::assertSame(['alice' => 400, 'bob' => -200, 'carol' => -200], $this->b->nets($this->ref));
    }

    #[Test]
    public function writersOfAnotherLedgerDoNotWait(): void
    {
        $other = new LedgerRef('trip-2');
        $this->a->ops->ensureLedger($other, new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));
        foreach (['alice', 'bob', 'carol'] as $member) {
            $this->a->ops->ensureMember($other, new MemberRef($member), null, Harness::as('host'));
        }
        $this->a->expense($other, 'alice', 300, 'alice', 'bob', 'carol');
        $done = [];
        $this->a->access->addListener(SplitKitEvents::ACCESS_CHECK, function (SplitAccessCheckEvent $event) use (&$done, $other): void {
            if ($event->action !== SplitAction::RecordSettlement || $done !== []) {
                return;
            }
            // A's unit on the first ledger is open here: ledger row, idempotency lookup (a miss) and members locked.
            // B writes the second ledger with the same idempotency key: no gap lock of A may make it wait (QSA-1).
            $done[] = $this->b->ops->recordSettlement($other, new SettlementInput(new MemberRef('bob'), new MemberRef('alice'), 100), new IdempotencyKey('same'), Harness::as('bob'));
            $done[] = $this->b->ops->ensureMember($other, new MemberRef('dave'), null, Harness::as('host'));
        });

        $this->settle($this->a, 100, 'same');

        self::assertCount(2, $done);
        self::assertSame(['alice' => 100, 'bob' => 0, 'carol' => -100], $this->a->nets($this->ref));
        self::assertSame(['alice' => 100, 'bob' => 0, 'carol' => -100, 'dave' => 0], $this->a->nets($other));
        self::assertSame(2, $this->a->idempotencyCount());
    }

    private function settle(Harness $harness, int $amount, string $key): OperationResult
    {
        return $harness->ops->recordSettlement($this->ref, new SettlementInput(new MemberRef('bob'), new MemberRef('alice'), $amount), new IdempotencyKey($key), Harness::as('bob'));
    }

    private function connection(Harness $harness): Connection
    {
        self::assertInstanceOf(Connection::class, $harness->connection);

        return $harness->connection;
    }
}

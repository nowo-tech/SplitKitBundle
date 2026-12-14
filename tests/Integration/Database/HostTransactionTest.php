<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\Database;

use ArrayObject;
use BackedEnum;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Nowo\AuditKitBundle\ActionLog\AbstractActionLog;
use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;
use Nowo\SplitKitBundle\Application\Input\SettlementInput;
use Nowo\SplitKitBundle\Application\SplitContext;
use Nowo\SplitKitBundle\Bridge\AuditKit\AuditKitSplitAuditSink;
use Nowo\SplitKitBundle\Domain\Event\ExpenseRecordedEvent;
use Nowo\SplitKitBundle\Domain\Exception\SettlementExceedsPendingException;
use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitBoundaryListener;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitQueue;
use Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity\SplitLedger;
use Nowo\SplitKitBundle\Tests\Fixtures\Harness;
use Nowo\SplitKitBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_slice;
use function count;

/**
 * A host that calls the bundle inside its own transaction on the same connection (contract section 9.1): the write
 * unit runs once as a nested level (savepoint); the host's rollback undoes it; a refused operation rolls back to its
 * savepoint only and leaves the host transaction usable, at the same nesting level. Events and audit wait for the
 * host's outermost commit and are dropped on its rollback (REQ-ARCH-001 rule 7).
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
        $events     = count($this->h->events->events);
        $audits     = count($this->h->audit->records);
        $connection->beginTransaction();
        $this->h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        self::assertSame(1, $connection->getTransactionNestingLevel());
        self::assertCount($events, $this->h->events->events, 'Events dispatched before the host committed.');
        self::assertCount($audits, $this->h->audit->records, 'Audit recorded before the host committed.');
        $connection->rollBack();

        self::assertSame(['alice' => 0, 'bob' => 0, 'carol' => 0], $this->h->nets($ref));
        self::assertSame([], $this->h->queries->expenses($ref, null, 10, Harness::as('alice'))->items);
        self::assertCount($events, $this->h->events->events, 'Events of a rolled-back write were dispatched.');
        self::assertCount($audits, $this->h->audit->records, 'Audit of a rolled-back write was recorded.');
        self::assertSame(0, $this->queue()->heldCount());
    }

    #[Test]
    public function eventsAndAuditFollowTheHostsOuterCommit(): void
    {
        $connection = $this->connection();
        $ref        = $this->h->trip();
        $events     = count($this->h->events->events);
        $audits     = count($this->h->audit->records);
        $connection->beginTransaction();
        $connection->beginTransaction();
        $this->h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $connection->commit();
        self::assertCount($events, $this->h->events->events, 'Events dispatched at an inner commit.');
        self::assertSame(1, $this->queue()->heldCount());
        $connection->commit();
        // Never inside the driver commit (QSA-v-1): committed, waiting for the next bundle call or the boundary.
        self::assertCount($events, $this->h->events->events);
        self::assertSame(1, $this->queue()->heldCount());

        (new AfterCommitBoundaryListener($this->queue()))->onBoundary();

        self::assertCount($events + 2, $this->h->events->events);
        self::assertCount($audits + 1, $this->h->audit->records);
        self::assertSame('create_expense', $this->h->audit->last()->operation);
        self::assertSame(0, $this->queue()->heldCount());
    }

    #[Test]
    public function theNextBundleWriteRunsWhatTheHostCommitted(): void
    {
        $connection = $this->connection();
        $ref        = $this->h->trip();
        $connection->beginTransaction();
        $this->h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $connection->commit();
        $audits = count($this->h->audit->records);

        $this->h->expense($ref, 'bob', 60, 'alice', 'bob', 'carol');

        // The held record of the host's unit first, then the new one.
        self::assertCount($audits + 2, $this->h->audit->records);
        self::assertSame(['create_expense', 'create_expense'], array_slice($this->h->audit->operations(), -2));
        self::assertSame(0, $this->queue()->heldCount());
    }

    #[Test]
    public function listenersAndAuditMayWriteOnTheSameConnectionAfterTheHostCommit(): void
    {
        $connection = $this->connection();
        $ref        = $this->h->trip();
        /** @var ArrayObject<int, array{int, bool}> $seen */
        $seen                      = new ArrayObject();
        $this->h->events->listener = function (object $event) use ($connection, $ref, $seen): void {
            if (!$event instanceof ExpenseRecordedEvent || $seen->count() > 0) {
                return;
            }
            $seen[] = [$connection->getTransactionNestingLevel(), $connection->isTransactionActive()];
            // A host listener writes through the bundle (its own write unit) and through the ORM (its own flush).
            $this->h->expense($ref, 'bob', 60, 'alice', 'bob', 'carol');
            $manager = TestDatabase::entityManager($connection);
            $at      = new DateTimeImmutable('2026-12-01 10:00:00');
            $manager->persist(new SplitLedger('00000000-0000-7000-8000-000000009999', 'host-orm', 'EUR', 2, 'open', 1, $at, $at));
            $manager->flush();
        };
        $recorder = new class($connection) implements ActionLogRecorderInterface {
            /** @var list<array{int, bool}> */
            public array $levels = [];

            public function __construct(private readonly Connection $connection)
            {
            }

            public function record(string|BackedEnum $action, ?object $actor = null, ?object $subject = null, array $context = [], ?string $scope = null): AbstractActionLog
            {
                return $this->recordAndFlush($action, $actor, $subject, $context, $scope);
            }

            public function recordAndFlush(string|BackedEnum $action, ?object $actor = null, ?object $subject = null, array $context = [], ?string $scope = null): AbstractActionLog
            {
                $this->levels[] = [$this->connection->getTransactionNestingLevel(), $this->connection->isTransactionActive()];
                // Like AuditKit's flush: its own transaction on the same connection.
                $this->connection->transactional(static fn (Connection $c): int => (int) $c->executeStatement('UPDATE nowo_split_ledger SET updated_at = updated_at WHERE ledger_ref = ?', ['trip']));

                return new class extends AbstractActionLog {
                };
            }
        };
        $this->h->audit->forward = new AuditKitSplitAuditSink($recorder);

        $connection->beginTransaction();
        $this->h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $connection->commit();
        self::assertSame([], $seen->getArrayCopy());
        (new AfterCommitBoundaryListener($this->queue()))->onBoundary();

        self::assertSame([[0, false]], $seen->getArrayCopy());
        self::assertNotSame([], $recorder->levels);
        foreach ($recorder->levels as $level) {
            self::assertSame([0, false], $level);
        }
        self::assertFalse($connection->isTransactionActive());
        self::assertSame(0, $connection->getTransactionNestingLevel());
        self::assertCount(2, $this->h->queries->expenses($ref, null, 10, Harness::as('alice'))->items);
        self::assertSame(['alice' => 180, 'bob' => -60, 'carol' => -120], $this->h->nets($ref));
        self::assertFalse($this->h->maintenance->verify($ref, false, SplitContext::console())[0]->hasDrift());
        self::assertSame('host-orm', $connection->fetchOne('SELECT ledger_ref FROM nowo_split_ledger WHERE id = ?', ['00000000-0000-7000-8000-000000009999']));
        self::assertSame(0, $this->queue()->heldCount());
    }

    #[Test]
    public function workStillHeldAtTheBoundaryIsDropped(): void
    {
        $connection = $this->connection();
        $ref        = $this->h->trip();
        $events     = count($this->h->events->events);
        $connection->beginTransaction();
        $this->h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        (new AfterCommitBoundaryListener($this->queue()))->onBoundary();
        self::assertSame(0, $this->queue()->heldCount());
        $connection->commit();

        self::assertCount($events, $this->h->events->events);
    }

    #[Test]
    public function workOfAHostSavepointRolledBackAloneIsDropped(): void
    {
        $connection = $this->connection();
        $ref        = $this->h->trip();
        $events     = count($this->h->events->events);
        $audits     = count($this->h->audit->records);
        $connection->beginTransaction();
        // The host's own nested part (DBAL savepoint), rolled back alone; the outer transaction commits.
        $connection->beginTransaction();
        $this->h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $connection->rollBack();
        $connection->commit();
        (new AfterCommitBoundaryListener($this->queue()))->onBoundary();

        self::assertSame(['alice' => 0, 'bob' => 0, 'carol' => 0], $this->h->nets($ref));
        self::assertCount($events, $this->h->events->events, 'Events of a rolled-back savepoint were dispatched.');
        self::assertCount($audits, $this->h->audit->records, 'Audit of a rolled-back savepoint was recorded.');
        self::assertSame(0, $this->queue()->heldCount());
    }

    #[Test]
    public function aRawHostSavepointKeepsTheWorkHeldBeforeIt(): void
    {
        $connection = $this->connection();
        $ref        = $this->h->trip();
        $audits     = count($this->h->audit->records);
        $connection->beginTransaction();
        $this->h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $connection->executeStatement('SAVEPOINT host_part');
        $this->h->expense($ref, 'bob', 60, 'alice', 'bob', 'carol');
        $connection->executeStatement('ROLLBACK TO SAVEPOINT host_part');
        $connection->commit();
        (new AfterCommitBoundaryListener($this->queue()))->onBoundary();

        self::assertSame(['alice' => 200, 'bob' => -100, 'carol' => -100], $this->h->nets($ref));
        self::assertCount($audits + 1, $this->h->audit->records);
        self::assertSame(0, $this->queue()->heldCount());
    }

    #[Test]
    public function aReleasedSavepointKeepsItsWorkWhenALaterOneRollsBack(): void
    {
        $connection = $this->connection();
        $ref        = $this->h->trip();
        $audits     = count($this->h->audit->records);
        $connection->beginTransaction();
        $connection->beginTransaction();
        $this->h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $connection->commit();
        // The same DBAL savepoint name again, rolled back: the released part above stays.
        $connection->beginTransaction();
        $this->h->expense($ref, 'bob', 60, 'alice', 'bob', 'carol');
        $connection->rollBack();
        $connection->commit();
        (new AfterCommitBoundaryListener($this->queue()))->onBoundary();

        self::assertSame(['alice' => 200, 'bob' => -100, 'carol' => -100], $this->h->nets($ref));
        self::assertCount($audits + 1, $this->h->audit->records);
        self::assertSame(0, $this->queue()->heldCount());
    }

    #[Test]
    public function quotedSavepointNamesKeepTheirCaseOnPostgreSql(): void
    {
        $connection = $this->connection();
        if (TestDatabase::family($connection) !== 'postgresql') {
            self::markTestSkipped('Double-quoted savepoint names are case-sensitive on PostgreSQL only.');
        }
        $ref    = $this->h->trip();
        $audits = count($this->h->audit->records);
        $connection->beginTransaction();
        $connection->executeStatement('SAVEPOINT "A"');
        $this->h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $connection->executeStatement('SAVEPOINT "a"');
        $this->h->expense($ref, 'bob', 60, 'alice', 'bob', 'carol');
        $connection->executeStatement('ROLLBACK TO SAVEPOINT "A"');
        $connection->commit();
        (new AfterCommitBoundaryListener($this->queue()))->onBoundary();

        self::assertSame(['alice' => 0, 'bob' => 0, 'carol' => 0], $this->h->nets($ref));
        self::assertCount($audits, $this->h->audit->records, 'Audit of a rolled-back savepoint was recorded.');
        self::assertSame(0, $this->queue()->heldCount());
    }

    #[Test]
    public function committedWorkSurvivesAReconnectBeforeTheDrain(): void
    {
        $connection = $this->connection();
        $ref        = $this->h->trip();
        $audits     = count($this->h->audit->records);
        $connection->beginTransaction();
        $this->h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $connection->commit();
        // The host closes the connection (or DBAL reconnects) before anything drains (QSA-v2-1).
        $connection->close();
        gc_collect_cycles();
        self::assertSame(1, $this->queue()->heldCount());

        (new AfterCommitBoundaryListener($this->queue()))->onBoundary();

        self::assertCount($audits + 1, $this->h->audit->records);
        self::assertSame(0, $this->queue()->heldCount());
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

    private function queue(): AfterCommitQueue
    {
        self::assertInstanceOf(AfterCommitQueue::class, $this->h->afterCommit);

        return $this->h->afterCommit;
    }

    private function connection(): Connection
    {
        self::assertInstanceOf(Connection::class, $this->h->connection);

        return $this->h->connection;
    }
}

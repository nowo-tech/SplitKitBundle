<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Fixtures;

use Closure;
use Doctrine\DBAL\Connection;
use Nowo\SplitKitBundle\Application\Input\ExpenseInput;
use Nowo\SplitKitBundle\Application\Input\ParticipantInput;
use Nowo\SplitKitBundle\Application\Input\SettlementInput;
use Nowo\SplitKitBundle\Application\LedgerMaintenance;
use Nowo\SplitKitBundle\Application\SplitContext;
use Nowo\SplitKitBundle\Application\SplitOperations;
use Nowo\SplitKitBundle\Application\SplitQueries;
use Nowo\SplitKitBundle\Application\View\OperationResult;
use Nowo\SplitKitBundle\Domain\Config\SplitKitSettings;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberId;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Domain\Model\SplitMode;
use Nowo\SplitKitBundle\Domain\Port\CurrencyExponentProviderInterface;
use Nowo\SplitKitBundle\Domain\Port\LedgerStoreInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitActorResolverInterface;
use Nowo\SplitKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitQueue;
use Nowo\SplitKitBundle\Infrastructure\Dbal\ConnectionOnlyRegistry;
use Nowo\SplitKitBundle\Infrastructure\Dbal\DbalLedgerStore;
use Nowo\SplitKitBundle\Infrastructure\Dbal\DbalWriteRunner;
use Nowo\SplitKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\SplitKitBundle\Infrastructure\Support\StaticConfigProvider;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\ConfigurableSplitKitAccessChecker;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\SplitKitGuard;
use Nowo\SplitKitBundle\Testing\Support\InMemoryLedgerStore;
use Nowo\SplitKitBundle\Testing\Support\InMemoryWriteRunner;
use Nowo\SplitKitBundle\Testing\Support\SequentialIdGenerator;
use Nowo\SplitKitBundle\Tests\Support\TestDatabase;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnit;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitPolicy;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcher;

use function assert;

/**
 * The application services on the in-memory store, the real guard and default checker (host and unauthenticated
 * HTTP calls decide with `canForActor()`), a mock clock (2026-12-01 10:00 UTC) and recording audit, events and log.
 */
final class Harness
{
    public InMemoryLedgerStore $memory;

    public LedgerStoreInterface $store;

    public MockClock $clock;

    public RecordingAuditSink $audit;

    public RecordingDispatcher $events;

    public RecordingLogger $logger;

    public EventDispatcher $access;

    public SplitOperations $ops;

    public SplitQueries $queries;

    public LedgerMaintenance $maintenance;

    public WriteRunnerInterface $writer;

    public ?AfterCommitQueue $afterCommit = null;

    public function __construct(
        public SplitKitSettings $settings = new SplitKitSettings(),
        ?CurrencyExponentProviderInterface $exponents = null,
        ?Closure $wrapWriter = null,
        ?SplitActorResolverInterface $actors = null,
        ?LedgerStoreInterface $store = null,
        ?WriteRunnerInterface $writer = null,
        public ?Connection $connection = null,
        int $firstId = 0,
    ) {
        $this->memory = new InMemoryLedgerStore();
        $this->store  = $store ?? $this->memory;
        $this->clock  = new MockClock('2026-12-01 10:00:00', 'UTC');
        $this->audit  = new RecordingAuditSink();
        $this->events = new RecordingDispatcher();
        $this->logger = new RecordingLogger();
        $this->access = new EventDispatcher();
        $guard        = new SplitKitGuard(new ConfigurableSplitKitAccessChecker(), $this->access, true);
        $actors ??= new FixedActorResolver(null);
        $writer ??= new InMemoryWriteRunner($this->memory);
        $wrapped = $wrapWriter instanceof Closure ? $wrapWriter($writer) : $writer;
        assert($wrapped instanceof WriteRunnerInterface);
        $this->writer      = $wrapped;
        $writer            = $this->writer;
        $config            = new StaticConfigProvider($this->settings);
        $this->ops         = new SplitOperations($this->store, $writer, $guard, $actors, $this->audit, $config, new SequentialIdGenerator($firstId), $this->clock, $this->events, $this->logger, $exponents);
        $this->queries     = new SplitQueries($this->store, $guard, $actors, $config);
        $this->maintenance = new LedgerMaintenance($this->store, $writer, $guard, $actors, $this->audit, $config, $this->clock, $this->logger);
    }

    /**
     * The application services on the DBAL store and write runner of a fresh test database (SQLite, or the CI
     * database of `NOWO_TEST_DATABASE_URL`).
     */
    public static function database(SplitKitSettings $settings = new SplitKitSettings(), ?Closure $wrapWriter = null, ?CurrencyExponentProviderInterface $exponents = null, ?SplitActorResolverInterface $actors = null): self
    {
        $queue        = new AfterCommitQueue(new RecordingLogger());
        [$connection] = TestDatabase::fresh(afterCommit: $queue);

        return self::onConnection($connection, $settings, $wrapWriter, $exponents, $actors, $queue);
    }

    /**
     * The application services on an existing connection (a second connection of a race test).
     */
    public static function onConnection(Connection $connection, SplitKitSettings $settings = new SplitKitSettings(), ?Closure $wrapWriter = null, ?CurrencyExponentProviderInterface $exponents = null, ?SplitActorResolverInterface $actors = null, ?AfterCommitQueue $afterCommit = null, int $firstId = 0): self
    {
        $writer = new DbalWriteRunner(
            new WriteUnit(new ConnectionOnlyRegistry($connection), new WriteUnitPolicy(3), null, new MockClock('2026-12-01 10:00:00', 'UTC')),
            DoctrineTransactionRunner::forConnection($connection, 1),
            $connection,
            $afterCommit,
        );
        $harness              = new self($settings, $exponents, $wrapWriter, $actors, new DbalLedgerStore($connection, new TableNames()), $writer, $connection, $firstId);
        $harness->afterCommit = $afterCommit;

        return $harness;
    }

    /**
     * Number of stored idempotency records.
     */
    public function idempotencyCount(): int
    {
        if ($this->connection instanceof Connection) {
            $count = $this->connection->fetchOne('SELECT COUNT(*) FROM nowo_split_idempotency');
            assert(is_numeric($count));

            return (int) $count;
        }

        return $this->memory->idempotencyCount();
    }

    /**
     * Overwrites a stored balance (drift).
     */
    public function corruptNet(MemberId $member, int $netMinor): void
    {
        if ($this->connection instanceof Connection) {
            $this->connection->update('nowo_split_member', ['net_minor' => $netMinor], ['id' => $member->value]);

            return;
        }
        $this->memory->corruptNet($member, $netMinor);
    }

    /**
     * Host-code context of an actor.
     */
    public static function as(string $actor): SplitContext
    {
        return SplitContext::host(new ActorRef($actor));
    }

    /**
     * The ledger `trip` (EUR, 2) with members `alice`, `bob`, `carol`.
     */
    public function trip(string ...$members): LedgerRef
    {
        $ref = new LedgerRef('trip');
        $this->ops->ensureLedger($ref, new CurrencyCode('EUR'), new MinorUnits(2), self::as('host'));
        foreach ($members === [] ? ['alice', 'bob', 'carol'] : $members as $member) {
            $this->ops->ensureMember($ref, new MemberRef($member), null, self::as('host'));
        }

        return $ref;
    }

    /**
     * An equal-split expense input.
     */
    public static function equal(string $payer, int $total, string ...$participants): ExpenseInput
    {
        return new ExpenseInput(new MemberRef($payer), $total, SplitMode::Equal, array_values(array_map(static fn (string $p): ParticipantInput => new ParticipantInput(new MemberRef($p)), $participants)));
    }

    /**
     * Records an equal-split expense paid by `$payer` (actor `$payer`).
     */
    public function expense(LedgerRef $ref, string $payer, int $total, string ...$participants): OperationResult
    {
        return $this->ops->createExpense($ref, self::equal($payer, $total, ...$participants), null, self::as($payer));
    }

    /**
     * Records a settlement `$from` → `$to` by `$from`.
     */
    public function settle(LedgerRef $ref, string $from, string $to, int $amount, string $key = 'k1'): OperationResult
    {
        return $this->ops->recordSettlement($ref, new SettlementInput(new MemberRef($from), new MemberRef($to), $amount), new IdempotencyKey($key), self::as($from));
    }

    /**
     * Member ref => net balance.
     *
     * @return array<string, int>
     */
    public function nets(LedgerRef $ref): array
    {
        $out = [];
        foreach ($this->queries->balances($ref, SplitContext::console())->balances as $balance) {
            $out[$balance->memberRef] = $balance->netMinor;
        }

        return $out;
    }
}

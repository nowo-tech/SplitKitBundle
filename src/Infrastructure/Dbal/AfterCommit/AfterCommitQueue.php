<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit;

use Closure;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use WeakMap;

use function array_filter;
use function array_slice;
use function array_values;
use function count;
use function spl_object_id;

/**
 * Work (events, audit) of write units that joined a host transaction, held until that transaction has committed
 * (REQ-ARCH-001 rule 7). {@see AfterCommitConnection} reports, per native connection, the outermost driver COMMIT (the
 * pending work becomes **committed**), the outermost ROLLBACK (pending work is dropped) and the savepoint statements:
 * `ROLLBACK TO SAVEPOINT` drops the work held since that savepoint was set, so a host that rolls back only its own
 * nested part never gets events for writes that were not stored (QDA-v-1 class). Only connections opened through
 * {@see AfterCommitMiddleware} are observed; the runner runs work at once on any other connection.
 *
 * Pending work and savepoints are keyed weakly by the native connection: they belong to its open transaction, which
 * ends with the connection. Committed work is kept by the DBAL connection in a plain list, so a close or a reconnect
 * before the drain never loses it (QSA-v2-1).
 *
 * Committed work never runs inside the driver commit: DBAL lowers its nesting level only after the driver commit
 * returns, so a listener writing on the same connection there would open a savepoint outside any transaction (QSA-v-1).
 * {@see drain()} runs it once the DBAL connection is back at nesting level 0 with no transaction open: at the next call
 * of the bundle's write runner and at the end of the main request, console command or Messenger message
 * ({@see AfterCommitBoundaryListener}). A host may also call {@see drain()} itself right after its commit.
 *
 * Worker-safe (FrankenPHP, kernel not reset): at every boundary committed work is drained and whatever cannot run
 * (never committed, or a transaction still open) is dropped with a warning, never carried into the next unit of work;
 * `kernel.reset` drops it too.
 */
final class AfterCommitQueue implements ResetInterface
{
    /** @var WeakMap<object, list<Closure(): void>> work of the open host transaction, by native connection */
    private WeakMap $pending;

    /** @var array<int, array{Connection, list<Closure(): void>}> work whose host transaction committed, by DBAL connection */
    private array $committed = [];

    /** @var WeakMap<object, Connection> the DBAL connection of each native connection with held work */
    private WeakMap $connections;

    /** @var WeakMap<object, list<array{string, int}>> open savepoints (name, pending work count when set), by native connection */
    private WeakMap $savepoints;

    /** @var WeakMap<object, true> */
    private WeakMap $observed;

    /**
     * @param LoggerInterface|null $logger failures of held work are logged here, never thrown (the data is committed)
     */
    public function __construct(private readonly ?LoggerInterface $logger = null)
    {
        // @igor-ignore - weak per-connection state, drained or emptied at every request / command / message boundary and on kernel.reset.
        $this->pending = new WeakMap();
        // @igor-ignore - weak per-connection state, drained or emptied at every request / command / message boundary and on kernel.reset.
        $this->connections = new WeakMap();
        // @igor-ignore - weak per-connection savepoint stack of the open transaction, emptied at its commit or rollback.
        $this->savepoints = new WeakMap();
        // @igor-ignore - weak set of connections opened through the middleware; holds no request data.
        $this->observed = new WeakMap();
    }

    /**
     * The middleware opened this native connection: its commits, rollbacks and savepoints are reported.
     */
    public function observe(object $nativeConnection): void
    {
        // @igor-ignore - weak set of connections opened through the middleware; holds no request data.
        $this->observed[$nativeConnection] = true;
    }

    /**
     * Whether commits, rollbacks and savepoints of this native connection are reported.
     */
    public function observes(object $nativeConnection): bool
    {
        return isset($this->observed[$nativeConnection]);
    }

    /**
     * Holds work until the outermost transaction of this connection has committed and DBAL is back at level 0.
     *
     * @param Closure(): void $work
     */
    public function hold(object $nativeConnection, Connection $connection, Closure $work): void
    {
        // @igor-ignore - weak per-connection state, drained or emptied at every boundary and on kernel.reset.
        $this->connections[$nativeConnection] = $connection;
        // @igor-ignore - weak per-connection state, drained or emptied at every boundary and on kernel.reset.
        $this->pending[$nativeConnection] = [...($this->pending[$nativeConnection] ?? []), $work];
    }

    /**
     * A savepoint was set (`SAVEPOINT name`): work held from now on belongs to it. An existing savepoint of the same
     * name is replaced (MySQL deletes it; on PostgreSQL the older one is shadowed and no longer tracked).
     */
    public function savepointSet(object $nativeConnection, string $name): void
    {
        $stack = array_values(array_filter($this->savepoints[$nativeConnection] ?? [], static fn (array $savepoint): bool => $savepoint[0] !== $name));
        // @igor-ignore - weak per-connection savepoint stack of the open transaction, emptied at its commit or rollback.
        $this->savepoints[$nativeConnection] = [...$stack, [$name, count($this->pending[$nativeConnection] ?? [])]];
    }

    /**
     * A savepoint was released (`RELEASE SAVEPOINT name`): its work now belongs to the enclosing level; the savepoint
     * and the ones set after it are gone.
     */
    public function savepointReleased(object $nativeConnection, string $name): void
    {
        $index = $this->savepointIndex($nativeConnection, $name);
        if ($index !== null) {
            // @igor-ignore - weak per-connection savepoint stack of the open transaction, emptied at its commit or rollback.
            $this->savepoints[$nativeConnection] = array_slice($this->savepoints[$nativeConnection] ?? [], 0, $index);
        }
    }

    /**
     * The transaction rolled back to a savepoint (`ROLLBACK TO SAVEPOINT name`): the work held since it was set is
     * dropped; the savepoint stays, the ones set after it are gone. An unknown savepoint drops nothing.
     */
    public function rolledBackToSavepoint(object $nativeConnection, string $name): void
    {
        $index = $this->savepointIndex($nativeConnection, $name);
        if ($index === null) {
            return;
        }
        $stack = $this->savepoints[$nativeConnection] ?? [];
        // @igor-ignore - weak per-connection state, drained or emptied at every boundary and on kernel.reset.
        $this->pending[$nativeConnection] = array_slice($this->pending[$nativeConnection] ?? [], 0, $stack[$index][1]);
        // @igor-ignore - weak per-connection savepoint stack of the open transaction, emptied at its commit or rollback.
        $this->savepoints[$nativeConnection] = array_slice($stack, 0, $index + 1);
    }

    /**
     * The outermost transaction of this connection committed (called from inside the driver commit): its pending work
     * becomes committed work, kept by the DBAL connection. Nothing runs here.
     */
    public function committed(object $nativeConnection): void
    {
        $work = $this->pending[$nativeConnection] ?? [];
        unset($this->pending[$nativeConnection], $this->savepoints[$nativeConnection]);
        $connection = $this->connections[$nativeConnection] ?? null;
        if ($work !== [] && $connection instanceof Connection) {
            $id = spl_object_id($connection);
            // @igor-ignore - committed work, drained or emptied at every boundary and on kernel.reset.
            $this->committed[$id] = [$connection, [...($this->committed[$id][1] ?? []), ...$work]];
        }
    }

    /**
     * The outermost transaction of this connection rolled back: forgets its pending work and savepoints.
     */
    public function rolledBack(object $nativeConnection): void
    {
        unset($this->pending[$nativeConnection], $this->savepoints[$nativeConnection]);
    }

    /**
     * Runs the committed work of every connection that is back at nesting level 0 with no transaction open (work
     * that runs a write may commit more work: drained in the same call). A failure is logged, never thrown.
     *
     * @return int work items run
     */
    public function drain(): int
    {
        $ran = 0;
        do {
            $batch = [];
            foreach ($this->committed as $id => [$connection, $work]) {
                if ($connection->getTransactionNestingLevel() === 0 && !$connection->isTransactionActive()) {
                    $batch[] = $work;
                    unset($this->committed[$id]);
                }
            }
            foreach ($batch as $work) {
                foreach ($work as $item) {
                    ++$ran;
                    try {
                        $item();
                    } catch (Throwable $failure) {
                        $this->logger?->error('Split kit after-commit work failed after the host transaction committed.', ['exception' => $failure::class]);
                    }
                }
            }
        } while ($batch !== []);

        return $ran;
    }

    /**
     * How many work items are held, pending or committed (all connections).
     */
    public function heldCount(): int
    {
        $count = 0;
        foreach ($this->pending as $work) {
            $count += count($work);
        }
        foreach ($this->committed as [, $work]) {
            $count += count($work);
        }

        return $count;
    }

    /**
     * Drops everything still held (request / command / message boundary after {@see drain()}, `kernel.reset`): work of
     * a transaction that never committed, or committed work whose connection still has a transaction open. Savepoints
     * of a transaction still open stay known, with no work held since them.
     */
    public function reset(): void
    {
        $count = $this->heldCount();
        if ($count > 0) {
            $this->logger?->warning('Split kit dropped after-commit work that could not run (no commit, or a transaction still open).', ['count' => $count]);
        }
        // @igor-ignore - weak per-connection state, drained or emptied at every boundary and on kernel.reset.
        $this->pending = new WeakMap();
        // @igor-ignore - committed work, drained or emptied at every boundary and on kernel.reset.
        $this->committed = [];
        // @igor-ignore - weak per-connection state, drained or emptied at every boundary and on kernel.reset.
        $this->connections = new WeakMap();
        foreach ($this->savepoints as $native => $stack) {
            $kept = [];
            foreach ($stack as [$name]) {
                $kept[] = [$name, 0];
            }
            // @igor-ignore - weak per-connection savepoint stack of the open transaction, emptied at its commit or rollback.
            $this->savepoints[$native] = $kept;
        }
    }

    /**
     * The position of the newest savepoint with this name, or null.
     */
    private function savepointIndex(object $nativeConnection, string $name): ?int
    {
        $stack = $this->savepoints[$nativeConnection] ?? [];
        for ($index = count($stack) - 1; $index >= 0; --$index) {
            if ($stack[$index][0] === $name) {
                return $index;
            }
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit;

use Closure;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use WeakMap;

use function count;

/**
 * Work (events, audit) held until the outermost commit of a host transaction that a write unit joined (REQ-ARCH-001
 * rule 7; the ReportKit after-commit design). Keyed weakly by the native connection: {@see AfterCommitConnection}
 * reports the outermost COMMIT (runs the work) and ROLLBACK (drops it). Only connections opened through
 * {@see AfterCommitMiddleware} are observed; the runner runs work at once on any other connection.
 *
 * Worker-safe (FrankenPHP, kernel not reset): whatever is still held at the end of the request, console command or
 * Messenger message is dropped with a warning ({@see AfterCommitBoundaryListener}), never carried into the next one;
 * `kernel.reset` drops it too.
 */
final class AfterCommitQueue implements ResetInterface
{
    /** @var WeakMap<object, list<Closure(): void>> */
    private WeakMap $held;

    /** @var WeakMap<object, true> */
    private WeakMap $observed;

    /**
     * @param LoggerInterface|null $logger failures of held work are logged here, never thrown (the data is committed)
     */
    public function __construct(private readonly ?LoggerInterface $logger = null)
    {
        // @igor-ignore - weak per-connection state, emptied at every request / command / message boundary and on kernel.reset.
        $this->held = new WeakMap();
        // @igor-ignore - weak set of connections opened through the middleware; holds no request data.
        $this->observed = new WeakMap();
    }

    /**
     * The middleware opened this native connection: its commits and rollbacks are reported.
     */
    public function observe(object $nativeConnection): void
    {
        // @igor-ignore - weak set of connections opened through the middleware; holds no request data.
        $this->observed[$nativeConnection] = true;
    }

    /**
     * Whether commits and rollbacks of this native connection are reported.
     */
    public function observes(object $nativeConnection): bool
    {
        return isset($this->observed[$nativeConnection]);
    }

    /**
     * Holds work until the outermost commit of this native connection.
     *
     * @param Closure(): void $work
     */
    public function hold(object $nativeConnection, Closure $work): void
    {
        // @igor-ignore - weak per-connection state, emptied at every request / command / message boundary and on kernel.reset.
        $this->held[$nativeConnection] = [...($this->held[$nativeConnection] ?? []), $work];
    }

    /**
     * The outermost transaction of this connection committed: runs and forgets its held work.
     */
    public function committed(object $nativeConnection): void
    {
        $work = $this->held[$nativeConnection] ?? [];
        unset($this->held[$nativeConnection]);
        foreach ($work as $item) {
            try {
                $item();
            } catch (Throwable $failure) {
                $this->logger?->error('Split kit after-commit work failed after the host transaction committed.', ['exception' => $failure::class]);
            }
        }
    }

    /**
     * The outermost transaction of this connection rolled back: forgets its held work.
     */
    public function rolledBack(object $nativeConnection): void
    {
        unset($this->held[$nativeConnection]);
    }

    /**
     * How many work items are held (all connections).
     */
    public function heldCount(): int
    {
        $count = 0;
        foreach ($this->held as $work) {
            $count += count($work);
        }

        return $count;
    }

    /**
     * Drops everything still held (request / command / message boundary, `kernel.reset`): the surrounding transaction
     * never committed.
     */
    public function reset(): void
    {
        $count = $this->heldCount();
        if ($count > 0) {
            $this->logger?->warning('Split kit dropped after-commit work of a host transaction that did not commit.', ['count' => $count]);
        }
        // @igor-ignore - weak per-connection state, emptied at every request / command / message boundary and on kernel.reset.
        $this->held = new WeakMap();
    }
}

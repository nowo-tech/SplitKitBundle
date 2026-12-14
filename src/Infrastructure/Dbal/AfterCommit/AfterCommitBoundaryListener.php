<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit;

use Symfony\Component\HttpKernel\Event\FinishRequestEvent;

/**
 * Drops the work of {@see AfterCommitQueue} still held at the end of a unit of work: the end of the main request
 * (`kernel.finish_request`), `kernel.terminate`, `console.terminate` and the Messenger worker events. Needed in
 * FrankenPHP worker mode, where `kernel.reset` does not run between requests.
 */
final readonly class AfterCommitBoundaryListener
{
    /**
     * Holds the queue.
     */
    public function __construct(private AfterCommitQueue $queue)
    {
    }

    /**
     * `kernel.finish_request`: main request only (a sub-request may finish inside the main request's transaction).
     */
    public function onFinishRequest(FinishRequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->queue->reset();
        }
    }

    /**
     * `kernel.terminate`, `console.terminate` and the Messenger worker events.
     */
    public function onBoundary(): void
    {
        $this->queue->reset();
    }
}

<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Bridge\Scheduler;

use Nowo\SplitKitBundle\Application\LedgerMaintenance;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Handles {@see PurgeSplitIdempotency}: deletes the idempotency records older than `idempotency.ttl`.
 */
#[AsMessageHandler(handles: PurgeSplitIdempotency::class)]
final readonly class PurgeSplitIdempotencyHandler
{
    /**
     * Builds the handler.
     */
    public function __construct(private LedgerMaintenance $maintenance, private ?LoggerInterface $logger = null)
    {
    }

    /**
     * Runs the purge (the message carries no data).
     */
    public function __invoke(): void
    {
        $deleted = $this->maintenance->purgeIdempotency();
        $this->logger?->info('Split idempotency purge deleted {count} record(s).', ['count' => $deleted]);
    }
}

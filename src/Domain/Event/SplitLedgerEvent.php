<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\Channel;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;

/**
 * Base of the ledger events (contract section 12.1): dispatched after the commit, never on a replay or a rollback;
 * ids, refs and amounts only (no labels, notes or reasons).
 */
abstract class SplitLedgerEvent
{
    /**
     * Builds the event.
     */
    public function __construct(
        public readonly LedgerRef $ledger,
        public readonly int $ledgerRevision,
        public readonly ActorRef $actor,
        public readonly Channel $channel,
        public readonly DateTimeImmutable $occurredAt,
    ) {
    }
}

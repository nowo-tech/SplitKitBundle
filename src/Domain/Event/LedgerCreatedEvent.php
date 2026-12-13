<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\Channel;
use Nowo\SplitKitBundle\Domain\Model\LedgerId;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;

/**
 * A ledger was created by `ensureLedger()`.
 */
final class LedgerCreatedEvent extends SplitLedgerEvent
{
    /**
     * Builds the event.
     */
    public function __construct(LedgerRef $ledger, int $ledgerRevision, ActorRef $actor, Channel $channel, DateTimeImmutable $occurredAt, public readonly LedgerId $ledgerId)
    {
        parent::__construct($ledger, $ledgerRevision, $actor, $channel, $occurredAt);
    }
}

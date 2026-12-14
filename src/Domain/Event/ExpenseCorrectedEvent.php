<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\Channel;
use Nowo\SplitKitBundle\Domain\Model\ExpenseId;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;

/**
 * An expense got a new revision (the old one stays readable).
 */
final class ExpenseCorrectedEvent extends SplitLedgerEvent
{
    /**
     * Builds the event.
     */
    public function __construct(LedgerRef $ledger, int $ledgerRevision, ActorRef $actor, Channel $channel, DateTimeImmutable $occurredAt, public readonly ExpenseId $expenseId, public readonly int $oldRevision, public readonly int $newRevision)
    {
        parent::__construct($ledger, $ledgerRevision, $actor, $channel, $occurredAt);
    }
}

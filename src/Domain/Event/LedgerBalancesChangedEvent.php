<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\Channel;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;

/**
 * The balances of some members changed (after any write that moves money).
 */
final class LedgerBalancesChangedEvent extends SplitLedgerEvent
{
    /**
     * Builds the event.
     *
     * @param list<MemberRef> $members the members whose balance changed, in ref order
     */
    public function __construct(LedgerRef $ledger, int $ledgerRevision, ActorRef $actor, Channel $channel, DateTimeImmutable $occurredAt, public readonly array $members)
    {
        parent::__construct($ledger, $ledgerRevision, $actor, $channel, $occurredAt);
    }
}

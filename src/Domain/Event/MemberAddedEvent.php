<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\Channel;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;

/**
 * A member joined (or rejoined) a ledger.
 */
final class MemberAddedEvent extends SplitLedgerEvent
{
    /**
     * Builds the event.
     */
    public function __construct(LedgerRef $ledger, int $ledgerRevision, ActorRef $actor, Channel $channel, DateTimeImmutable $occurredAt, public readonly MemberRef $member)
    {
        parent::__construct($ledger, $ledgerRevision, $actor, $channel, $occurredAt);
    }
}

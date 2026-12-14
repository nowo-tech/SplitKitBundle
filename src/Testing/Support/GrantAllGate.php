<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Testing\Support;

use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\Channel;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Domain\Port\SplitAccessGateInterface;

/**
 * A gate that grants everything, for unit tests of host code that do not test access.
 */
final readonly class GrantAllGate implements SplitAccessGateInterface
{
    /**
     * {@inheritDoc}
     */
    public function isGranted(SplitAction $action, LedgerRef $ledger, SplitSubject $subject, Channel $channel, ActorRef $actor): bool
    {
        return true;
    }
}

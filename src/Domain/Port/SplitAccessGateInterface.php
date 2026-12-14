<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Port;

use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\Channel;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;

/**
 * The decision the application layer asks before every read and write: the checker's answer for the channel, then
 * the `nowo_split_kit.access_check` listeners. Default implementation: the bundle's guard.
 */
interface SplitAccessGateInterface
{
    /**
     * Whether the actor may do the action on the ledger through the channel.
     */
    public function isGranted(SplitAction $action, LedgerRef $ledger, SplitSubject $subject, Channel $channel, ActorRef $actor): bool;
}

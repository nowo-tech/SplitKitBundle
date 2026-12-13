<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Port;

use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;

/**
 * Who may do what on a ledger (house access pattern, contract section 11.2). Replace it by alias
 * (`security.access_checker`) to map your own permissions, e.g. a DDD host's membership port. `?object $user` is the
 * security user (typed `object` on purpose: no framework type in a port). Deny by default.
 */
interface SplitKitAccessCheckerInterface
{
    /**
     * Whether the user may open the ledger pages at all (UI, 0.2).
     */
    public function canUseArea(?object $user, LedgerRef $ledger): bool;

    /**
     * Whether the user may do the action (HTTP / API channel).
     */
    public function can(?object $user, SplitAction $action, LedgerRef $ledger, SplitSubject $subject): bool;

    /**
     * Whether the actor may do the action without a security user (host application code, no session).
     */
    public function canForActor(ActorRef $actor, SplitAction $action, LedgerRef $ledger, SplitSubject $subject): bool;
}

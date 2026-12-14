<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\Internal;

use Nowo\SplitKitBundle\Application\SplitContext;
use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\SplitKitBundle\Domain\Exception\LedgerNotFoundException;
use Nowo\SplitKitBundle\Domain\Ledger\Ledger;
use Nowo\SplitKitBundle\Domain\Ledger\Member;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\LedgerStatus;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Domain\Port\LedgerStoreInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitAccessGateInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitActorResolverInterface;

/**
 * The access steps shared by the application services: resolve the actor, find a visible ledger (`SPLIT_VIEW`, else
 * `ACCESS_001` as "not found"), authorise an action (`ACCESS_002`). Stateless.
 *
 * @internal
 */
final readonly class Access
{
    /**
     * Builds the helper.
     */
    public function __construct(
        private LedgerStoreInterface $store,
        private SplitAccessGateInterface $gate,
        private SplitActorResolverInterface $actors,
    ) {
    }

    /**
     * The context of a call (default: HTTP channel).
     */
    public function context(?SplitContext $context): SplitContext
    {
        return $context ?? SplitContext::http();
    }

    /**
     * The actor of the call: explicit, else the resolver's; none ⇒ `ACCESS_001`.
     *
     * @throws AccessDeniedException
     */
    public function actor(SplitContext $context): ActorRef
    {
        return $context->actor ?? $this->actors->current() ?? throw new AccessDeniedException(true);
    }

    /**
     * The ledger, if it exists and is not being purged (no access check: management operations authorise their own
     * action instead of `SPLIT_VIEW`).
     *
     * @throws LedgerNotFoundException
     */
    public function existingLedger(LedgerRef $ref): Ledger
    {
        $ledger = $this->store->findLedger($ref);
        if (!$ledger instanceof Ledger || $ledger->status === LedgerStatus::Purging) {
            throw new LedgerNotFoundException();
        }

        return $ledger;
    }

    /**
     * The ledger, if it exists, is not being purged and the actor may view it.
     *
     * @throws LedgerNotFoundException
     * @throws AccessDeniedException
     */
    public function visibleLedger(LedgerRef $ref, SplitContext $context, ActorRef $actor): Ledger
    {
        $ledger  = $this->existingLedger($ref);
        $subject = new SplitSubject(actorMember: self::actorMember($this->store->members($ledger->id), $actor));
        if (!$this->gate->isGranted(SplitAction::View, $ref, $subject, $context->channel, $actor)) {
            throw new AccessDeniedException(true);
        }

        return $ledger;
    }

    /**
     * Authorises an action (`ACCESS_002` when denied).
     *
     * @throws AccessDeniedException
     */
    public function authorize(SplitAction $action, LedgerRef $ledger, SplitSubject $subject, SplitContext $context, ActorRef $actor): void
    {
        if (!$this->gate->isGranted($action, $ledger, $subject, $context->channel, $actor)) {
            throw new AccessDeniedException(false);
        }
    }

    /**
     * The `Active` member whose ref equals the actor.
     *
     * @param list<Member> $members
     */
    public static function actorMember(array $members, ActorRef $actor): ?MemberRef
    {
        foreach ($members as $member) {
            if ($member->isActive() && $member->ref->value === $actor->value) {
                return $member->ref;
            }
        }

        return null;
    }
}

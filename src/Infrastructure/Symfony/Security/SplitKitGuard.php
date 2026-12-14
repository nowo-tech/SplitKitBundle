<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\Security;

use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\Channel;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Domain\Port\SplitAccessGateInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitActorResolverInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitKitAccessCheckerInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitUserActorResolverInterface;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Event\SplitAccessCheckEvent;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Event\SplitKitEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * The guard (house access pattern, contract section 11.3). Default decision, then `nowo_split_kit.access_check`
 * listeners:
 *
 * - console: granted (an operator with shell access; writes name `--actor`), listeners may deny;
 * - host code: `ManageMembers` / `ManageLedger` granted, every other action `canForActor()`;
 * - HTTP / API with a security user bound to the actor ({@see actorFor()}: the actor resolver's `actorFor($user)` when it
 *   implements {@see SplitUserActorResolverInterface}, else the user identifier): `can()`;
 * - otherwise (no user, or another actor): `canForActor()` when `allow_unauthenticated` (demos), else denied.
 *
 * The user is read from the token storage on every call, {@see isGrantedForUser()} takes it from the caller (the
 * voter's token); nothing is kept.
 */
final readonly class SplitKitGuard implements SplitAccessGateInterface
{
    /**
     * Builds the guard.
     */
    public function __construct(
        private SplitKitAccessCheckerInterface $checker,
        private EventDispatcherInterface $dispatcher,
        private bool $allowUnauthenticated = false,
        private ?TokenStorageInterface $tokens = null,
        private ?SplitActorResolverInterface $actors = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function isGranted(SplitAction $action, LedgerRef $ledger, SplitSubject $subject, Channel $channel, ActorRef $actor): bool
    {
        return $this->isGrantedForUser($action, $ledger, $subject, $channel, $actor, $this->tokens?->getToken()?->getUser());
    }

    /**
     * The same decision for a given security user instead of the token storage's one.
     */
    public function isGrantedForUser(SplitAction $action, LedgerRef $ledger, SplitSubject $subject, Channel $channel, ActorRef $actor, ?object $user): bool
    {
        $event = new SplitAccessCheckEvent($action, $ledger, $subject, $channel, $actor, $user, $this->defaultDecision($action, $ledger, $subject, $channel, $actor, $user));
        $this->dispatcher->dispatch($event, SplitKitEvents::ACCESS_CHECK);

        return $event->isGranted();
    }

    /**
     * The actor a security user acts as: the resolver's mapping when it implements
     * {@see SplitUserActorResolverInterface}, else the user identifier; never the reserved `system`.
     */
    public function actorFor(?object $user): ?ActorRef
    {
        if ($user === null) {
            return null;
        }
        $actor = $this->actors instanceof SplitUserActorResolverInterface
            ? $this->actors->actorFor($user)
            : ($user instanceof UserInterface ? SecurityActorResolver::fromIdentifier($user->getUserIdentifier()) : null);

        return $actor instanceof ActorRef && $actor->value !== ActorRef::SYSTEM ? $actor : null;
    }

    /**
     * The decision before listeners.
     */
    private function defaultDecision(SplitAction $action, LedgerRef $ledger, SplitSubject $subject, Channel $channel, ActorRef $actor, ?object $user): bool
    {
        if ($channel === Channel::Console) {
            return true;
        }
        if ($channel === Channel::Host) {
            return $action === SplitAction::ManageMembers || $action === SplitAction::ManageLedger || $this->checker->canForActor($actor, $action, $ledger, $subject);
        }
        if ($this->actorFor($user)?->equals($actor) === true) {
            return $this->checker->can($user, $action, $ledger, $subject);
        }

        return $this->allowUnauthenticated && $this->checker->canForActor($actor, $action, $ledger, $subject);
    }
}

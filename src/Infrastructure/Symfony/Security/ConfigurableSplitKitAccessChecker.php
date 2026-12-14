<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\Security;

use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Domain\Port\SplitActorResolverInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitKitAccessCheckerInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitUserActorResolverInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The default policy (contract section 11.3), deny by default. The actor is a member when an `Active` member has the
 * actor's ref; a manager holds one of `security.manager_roles` (default none: nobody). A security user's actor is
 * the actor resolver's `actorFor($user)` when it implements {@see SplitUserActorResolverInterface}, else the user
 * identifier.
 *
 * | Action | Rule |
 * |---|---|
 * | View, CreateExpense | member or manager |
 * | CorrectExpense, VoidExpense | creator or payer, or manager |
 * | CorrectSettledExpense | manager only (Q-SPL-4) |
 * | RecordSettlement | a party: `from` or `to` (Q-SPL-6) |
 * | VoidSettlement | the recorder within the void window, or manager |
 * | ManageMembers, ManageLedger | manager (host and console code are granted by the guard) |
 */
final readonly class ConfigurableSplitKitAccessChecker implements SplitKitAccessCheckerInterface
{
    /**
     * @param list<string> $managerRoles
     */
    public function __construct(
        private array $managerRoles = [],
        private ?RoleHierarchyInterface $roleHierarchy = null,
        private ?SplitActorResolverInterface $actors = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function canUseArea(?object $user, LedgerRef $ledger): bool
    {
        return $user instanceof UserInterface;
    }

    /**
     * {@inheritDoc}
     */
    public function can(?object $user, SplitAction $action, LedgerRef $ledger, SplitSubject $subject): bool
    {
        if (!$user instanceof UserInterface) {
            return false;
        }
        $actor = $this->actors instanceof SplitUserActorResolverInterface ? $this->actors->actorFor($user) : SecurityActorResolver::fromIdentifier($user->getUserIdentifier());
        if (!$actor instanceof ActorRef || $actor->value === ActorRef::SYSTEM) {
            return false;
        }

        return $this->decide($actor, $action, $subject, $this->isManager($user));
    }

    /**
     * {@inheritDoc}
     */
    public function canForActor(ActorRef $actor, SplitAction $action, LedgerRef $ledger, SplitSubject $subject): bool
    {
        return $this->decide($actor, $action, $subject, false);
    }

    /**
     * The rule table.
     */
    private function decide(ActorRef $actor, SplitAction $action, SplitSubject $subject, bool $manager): bool
    {
        $member = $subject->actorMember instanceof MemberRef && $subject->actorMember->value === $actor->value;

        return $manager || match ($action) {
            SplitAction::View, SplitAction::CreateExpense         => $member,
            SplitAction::CorrectExpense, SplitAction::VoidExpense => $member && (($subject->createdBy?->equals($actor) ?? false) || ($subject->payer instanceof MemberRef && $subject->payer->value === $actor->value)),
            SplitAction::RecordSettlement                         => $member && (($subject->from instanceof MemberRef && $subject->from->value === $actor->value) || ($subject->to instanceof MemberRef && $subject->to->value === $actor->value)),
            SplitAction::VoidSettlement                           => $member && $subject->withinVoidWindow && ($subject->createdBy?->equals($actor) ?? false),
            default                                               => false,
        };
    }

    /**
     * Whether the user holds a manager role (role hierarchy applied).
     */
    private function isManager(UserInterface $user): bool
    {
        if ($this->managerRoles === []) {
            return false;
        }
        $held = $user->getRoles();
        if ($this->roleHierarchy instanceof RoleHierarchyInterface) {
            $held = $this->roleHierarchy->getReachableRoleNames($held);
        }

        return array_intersect($held, $this->managerRoles) !== [];
    }
}

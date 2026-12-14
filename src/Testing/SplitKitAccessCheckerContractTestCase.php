<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Testing;

use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Domain\Port\SplitKitAccessCheckerInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The access-checker contract test kit (contract section 11.3), shipped so a host that replaces the default checker
 * keeps the bundle's safety floor: extend it, implement the two hooks, run it with the host's tests. It checks that
 * nothing is granted without a user, that a stranger (not a member, not a manager) is denied everything, that a
 * correction of a settled expense is never granted to a plain member (Q-SPL-4) and that a settlement is recorded only
 * by one of its parties (Q-SPL-6) unless the user manages the ledger. A baseline check (a member may view the ledger)
 * proves the refs reach the checker's rules: a checker that refuses them for their shape would pass every denial
 * without testing anything.
 *
 * The refs default to short names (`contract-ledger`, `alice`, `bob`, `carol`, `mallory`). A host whose refs have
 * another shape (UUIDs, prefixed ids) overrides {@see ledgerRef()} and {@see memberRef()}.
 */
abstract class SplitKitAccessCheckerContractTestCase extends TestCase
{
    /**
     * The checker under test.
     */
    abstract protected function createChecker(): SplitKitAccessCheckerInterface;

    /**
     * A security user of the host, without any manager permission, that acts as `$identifier`: the actor ref of a
     * member from {@see memberRef()} (with the default actor resolver the user identifier is that ref; with a
     * `SplitUserActorResolverInterface` mapping, a user whose `actorFor()` is that ref).
     */
    abstract protected function createPlainUser(string $identifier): object;

    /**
     * The ledger of the checks. Override it to give a ref of the host's shape.
     */
    protected function ledgerRef(): LedgerRef
    {
        return new LedgerRef('contract-ledger');
    }

    /**
     * The member ref of a role of the checks (`alice`, `bob`, `carol` are members, `mallory` is a stranger); the actor
     * of that member has the same value. Override it to give refs of the host's shape (distinct per role).
     */
    protected function memberRef(string $role): MemberRef
    {
        return new MemberRef($role);
    }

    /**
     * The refs reach the rules: a plain member may view the ledger.
     */
    #[Test]
    public function itLetsAMemberViewTheLedger(): void
    {
        $alice   = $this->memberRef('alice');
        $subject = new SplitSubject(actorMember: $alice);

        self::assertTrue(
            $this->createChecker()->can($this->createPlainUser($alice->value), SplitAction::View, $this->ledgerRef(), $subject),
            'A member cannot view the ledger: the checker refuses the test refs; override ledgerRef() / memberRef() with refs of your shape.',
        );
    }

    /**
     * Nothing is granted without a user.
     */
    #[Test]
    public function itDeniesEveryActionWithoutAUser(): void
    {
        $checker = $this->createChecker();
        foreach (SplitAction::cases() as $action) {
            self::assertFalse($checker->can(null, $action, $this->ledgerRef(), new SplitSubject(actorMember: $this->memberRef('alice'))), $action->value);
        }
    }

    /**
     * A user who is not a member of the ledger gets nothing.
     */
    #[Test]
    public function itDeniesAStranger(): void
    {
        $checker  = $this->createChecker();
        $mallory  = $this->memberRef('mallory');
        $stranger = $this->createPlainUser($mallory->value);
        $subject  = new SplitSubject(payer: $this->memberRef('alice'), from: $this->memberRef('alice'), to: $this->memberRef('bob'));
        foreach (SplitAction::cases() as $action) {
            self::assertFalse($checker->can($stranger, $action, $this->ledgerRef(), $subject), $action->value);
            self::assertFalse($checker->canForActor(new ActorRef($mallory->value), $action, $this->ledgerRef(), $subject), $action->value);
        }
    }

    /**
     * A plain member never corrects a settled expense.
     */
    #[Test]
    public function itKeepsSettledCorrectionsForManagers(): void
    {
        $alice   = $this->memberRef('alice');
        $subject = new SplitSubject(actorMember: $alice, payer: $alice, createdBy: new ActorRef($alice->value), hasLaterSettlement: true);

        self::assertFalse($this->createChecker()->can($this->createPlainUser($alice->value), SplitAction::CorrectSettledExpense, $this->ledgerRef(), $subject));
    }

    /**
     * A plain member records only settlements where they are a party.
     */
    #[Test]
    public function itLetsOnlyAPartyRecordASettlement(): void
    {
        $checker = $this->createChecker();
        $carol   = $this->memberRef('carol');
        $subject = new SplitSubject(actorMember: $carol, from: $this->memberRef('alice'), to: $this->memberRef('bob'));

        self::assertFalse($checker->can($this->createPlainUser($carol->value), SplitAction::RecordSettlement, $this->ledgerRef(), $subject));
        self::assertFalse($checker->canForActor(new ActorRef($carol->value), SplitAction::RecordSettlement, $this->ledgerRef(), $subject));
    }
}

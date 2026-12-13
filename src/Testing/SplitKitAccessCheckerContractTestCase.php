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
 * by one of its parties (Q-SPL-6) unless the user manages the ledger.
 */
abstract class SplitKitAccessCheckerContractTestCase extends TestCase
{
    /**
     * The checker under test.
     */
    abstract protected function createChecker(): SplitKitAccessCheckerInterface;

    /**
     * A security user of the host whose identifier is `$identifier`, without any manager permission.
     */
    abstract protected function createPlainUser(string $identifier): object;

    /**
     * Nothing is granted without a user.
     */
    #[Test]
    public function itDeniesEveryActionWithoutAUser(): void
    {
        $checker = $this->createChecker();
        foreach (SplitAction::cases() as $action) {
            self::assertFalse($checker->can(null, $action, self::ledger(), new SplitSubject(actorMember: new MemberRef('alice'))), $action->value);
        }
    }

    /**
     * A user who is not a member of the ledger gets nothing.
     */
    #[Test]
    public function itDeniesAStranger(): void
    {
        $checker  = $this->createChecker();
        $stranger = $this->createPlainUser('mallory');
        $subject  = new SplitSubject(payer: new MemberRef('alice'), from: new MemberRef('alice'), to: new MemberRef('bob'));
        foreach (SplitAction::cases() as $action) {
            self::assertFalse($checker->can($stranger, $action, self::ledger(), $subject), $action->value);
            self::assertFalse($checker->canForActor(new ActorRef('mallory'), $action, self::ledger(), $subject), $action->value);
        }
    }

    /**
     * A plain member never corrects a settled expense.
     */
    #[Test]
    public function itKeepsSettledCorrectionsForManagers(): void
    {
        $subject = new SplitSubject(actorMember: new MemberRef('alice'), payer: new MemberRef('alice'), createdBy: new ActorRef('alice'), hasLaterSettlement: true);

        self::assertFalse($this->createChecker()->can($this->createPlainUser('alice'), SplitAction::CorrectSettledExpense, self::ledger(), $subject));
    }

    /**
     * A plain member records only settlements where they are a party.
     */
    #[Test]
    public function itLetsOnlyAPartyRecordASettlement(): void
    {
        $checker = $this->createChecker();
        $subject = new SplitSubject(actorMember: new MemberRef('carol'), from: new MemberRef('alice'), to: new MemberRef('bob'));

        self::assertFalse($checker->can($this->createPlainUser('carol'), SplitAction::RecordSettlement, self::ledger(), $subject));
        self::assertFalse($checker->canForActor(new ActorRef('carol'), SplitAction::RecordSettlement, self::ledger(), $subject));
    }

    /**
     * The ledger of the checks.
     */
    private static function ledger(): LedgerRef
    {
        return new LedgerRef('contract-ledger');
    }
}

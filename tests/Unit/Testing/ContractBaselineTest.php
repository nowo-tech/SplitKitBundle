<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Unit\Testing;

use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Domain\Port\SplitKitAccessCheckerInterface;
use Nowo\SplitKitBundle\Testing\SplitKitAccessCheckerContractTestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * The kit's baseline catches a checker that refuses the test refs for their shape (it would pass every denial).
 */
final class ContractBaselineTest extends TestCase
{
    #[Test]
    public function aCheckerThatRefusesTheRefsFailsTheBaseline(): void
    {
        $kit = new class('itLetsAMemberViewTheLedger') extends SplitKitAccessCheckerContractTestCase {
            protected function createChecker(): SplitKitAccessCheckerInterface
            {
                // Accepts only UUID-shaped ledger refs: the default `contract-ledger` is refused.
                return new class implements SplitKitAccessCheckerInterface {
                    public function canUseArea(?object $user, LedgerRef $ledger): bool
                    {
                        return false;
                    }

                    public function can(?object $user, SplitAction $action, LedgerRef $ledger, SplitSubject $subject): bool
                    {
                        return preg_match('/^[0-9a-f-]{36}$/', $ledger->value) === 1 && $subject->actorMember instanceof MemberRef;
                    }

                    public function canForActor(ActorRef $actor, SplitAction $action, LedgerRef $ledger, SplitSubject $subject): bool
                    {
                        return false;
                    }
                };
            }

            protected function createPlainUser(string $identifier): InMemoryUser
            {
                return new InMemoryUser($identifier, null);
            }
        };

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('override ledgerRef() / memberRef()');
        $kit->itLetsAMemberViewTheLedger();
    }
}

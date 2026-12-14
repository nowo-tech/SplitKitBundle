<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Unit\Application;

use Closure;
use Nowo\SplitKitBundle\Application\Input\ExpenseInput;
use Nowo\SplitKitBundle\Application\Input\ParticipantInput;
use Nowo\SplitKitBundle\Application\Input\SettlementInput;
use Nowo\SplitKitBundle\Application\SplitContext;
use Nowo\SplitKitBundle\Application\View\BalanceView;
use Nowo\SplitKitBundle\Application\View\LedgerView;
use Nowo\SplitKitBundle\Application\View\MemberBalance;
use Nowo\SplitKitBundle\Application\View\OperationResult;
use Nowo\SplitKitBundle\Application\View\RevisionView;
use Nowo\SplitKitBundle\Application\View\ShareView;
use Nowo\SplitKitBundle\Domain\Config\SplitKitSettings;
use Nowo\SplitKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\SplitKitBundle\Domain\Exception\AlreadyVoidedException;
use Nowo\SplitKitBundle\Domain\Exception\AmountOutOfRangeException;
use Nowo\SplitKitBundle\Domain\Exception\CurrencyChangeRefusedException;
use Nowo\SplitKitBundle\Domain\Exception\FactNotFoundException;
use Nowo\SplitKitBundle\Domain\Exception\IdempotencyKeyRequiredException;
use Nowo\SplitKitBundle\Domain\Exception\IdempotencyKeyReusedException;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Exception\LedgerFullException;
use Nowo\SplitKitBundle\Domain\Exception\LedgerLockedException;
use Nowo\SplitKitBundle\Domain\Exception\LedgerNotFoundException;
use Nowo\SplitKitBundle\Domain\Exception\MemberHasBalanceException;
use Nowo\SplitKitBundle\Domain\Exception\SamePartyException;
use Nowo\SplitKitBundle\Domain\Exception\SettlementExceedsPendingException;
use Nowo\SplitKitBundle\Domain\Exception\StaleRevisionException;
use Nowo\SplitKitBundle\Domain\Exception\UnknownMemberException;
use Nowo\SplitKitBundle\Domain\Ledger\Ledger;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\ExpenseId;
use Nowo\SplitKitBundle\Domain\Model\ExpenseStatus;
use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\LedgerStatus;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\MemberStatus;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Domain\Model\OperationName;
use Nowo\SplitKitBundle\Domain\Model\SettlementId;
use Nowo\SplitKitBundle\Domain\Model\SettlementStatus;
use Nowo\SplitKitBundle\Domain\Model\SplitMode;
use Nowo\SplitKitBundle\Domain\Port\CurrencyExponentProviderInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitActorResolverInterface;
use Nowo\SplitKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Event\SplitAccessCheckEvent;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Event\SplitKitEvents;
use Nowo\SplitKitBundle\Tests\Fixtures\FailingWriteRunner;
use Nowo\SplitKitBundle\Tests\Fixtures\FixedActorResolver;
use Nowo\SplitKitBundle\Tests\Fixtures\Harness;
use Nowo\TransactionContract\ConcurrencyConflict;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_slice;
use function assert;
use function count;

class SplitOperationsTest extends TestCase
{
    #[Test]
    public function ensureLedgerIsIdempotentAndAudited(): void
    {
        $h   = $this->harness();
        $ref = new LedgerRef('trip');
        $one = $h->ops->ensureLedger($ref, new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));
        $two = $h->ops->ensureLedger($ref, new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));

        self::assertSame($one->id, $two->id);
        self::assertSame(LedgerStatus::Open, $one->status);
        self::assertSame(['ensure_ledger'], $h->audit->operations());
        self::assertSame(['LedgerCreatedEvent'], $h->events->names());

        $this->expectException(CurrencyChangeRefusedException::class);
        $h->ops->ensureLedger($ref, new CurrencyCode('USD'), new MinorUnits(2), Harness::as('host'));
    }

    #[Test]
    public function ensureLedgerRefusesAnExponentTheCatalogueContradicts(): void
    {
        $h = $this->harness(exponents: new class implements CurrencyExponentProviderInterface {
            public function minorUnits(CurrencyCode $currency): ?MinorUnits
            {
                return $currency->value === 'JPY' ? new MinorUnits(0) : null;
            }
        });
        $h->ops->ensureLedger(new LedgerRef('yen'), new CurrencyCode('JPY'), new MinorUnits(0), Harness::as('host'));
        $h->ops->ensureLedger(new LedgerRef('other'), new CurrencyCode('XTS'), new MinorUnits(3), Harness::as('host'));

        try {
            $h->ops->ensureLedger(new LedgerRef('bad'), new CurrencyCode('JPY'), new MinorUnits(2), Harness::as('host'));
            self::fail('Exponent accepted.');
        } catch (InvalidValueException $e) {
            self::assertSame(['field' => 'minor_units'], $e->parameters());
        }
    }

    #[Test]
    public function anEqualSplitKeepsTheBalancesAtZeroSum(): void
    {
        $h      = $this->harness();
        $ref    = $h->trip();
        $result = $h->expense($ref, 'alice', 1000, 'alice', 'bob', 'carol');

        self::assertSame(1, $result->revision);
        self::assertFalse($result->replayed);
        self::assertSame(['alice' => 666, 'bob' => -333, 'carol' => -333], $h->nets($ref));
        self::assertSame(['ExpenseRecordedEvent', 'LedgerBalancesChangedEvent'], array_slice($h->events->names(), -2));
        $view = $h->queries->expense($ref, new ExpenseId($result->id), Harness::as('alice'));
        self::assertSame([334, 333, 333], array_map(static fn (ShareView $s): int => $s->amountMinor, $view->current->shares));
        self::assertSame('create_expense', $h->audit->last()->operation);
    }

    #[Test]
    public function payerAndParticipantsMustBeActiveMembers(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        try {
            $h->expense($ref, 'alice', 100, 'alice', 'zoe');
            self::fail('Unknown participant accepted.');
        } catch (UnknownMemberException $e) {
            self::assertSame(['role' => 'participant'], $e->parameters());
        }
        $h->ops->leaveMember($ref, new MemberRef('carol'), Harness::as('host'));
        $this->expectException(UnknownMemberException::class);
        $h->ops->createExpense($ref, Harness::equal('carol', 100, 'alice'), null, Harness::as('alice'));
    }

    /**
     * REQ-SEC-006: look-alike refs are other refs. A look-alike member is unknown (SPLIT_002), a look-alike ledger
     * is not found (SPLIT_001); refs that only differ by Unicode normalisation stay two members.
     */
    #[Test]
    public function lookAlikeRefsAreOtherRefs(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        foreach (['Bob', 'b\u{00F3}b', 'bo\u{0301}b', 'bob\u{00AD}'] as $lookAlike) {
            try {
                $h->expense($ref, 'alice', 100, 'alice', $lookAlike);
                self::fail('A look-alike participant was accepted.');
            } catch (UnknownMemberException|InvalidValueException) {
            }
        }
        try {
            $h->queries->balances(new LedgerRef('Trip'), Harness::as('alice'));
            self::fail('A look-alike ledger was found.');
        } catch (LedgerNotFoundException) {
        }
        $h->ops->ensureMember($ref, new MemberRef('b\u{00F3}b'), null, Harness::as('host'));
        $h->ops->ensureMember($ref, new MemberRef('bo\u{0301}b'), null, Harness::as('host'));
        self::assertCount(5, $h->nets($ref));
    }

    #[Test]
    public function amountsOutsideTheLimitsAreRefused(): void
    {
        $h   = $this->harness(new SplitKitSettings(maxAmountMinor: 1000));
        $ref = $h->trip();
        try {
            $h->expense($ref, 'alice', 1001, 'alice');
            self::fail('Amount accepted.');
        } catch (AmountOutOfRangeException $e) {
            self::assertSame(['maxMinor' => 1000], $e->parameters());
        }
        $this->expectException(AmountOutOfRangeException::class);
        $h->settle($ref, 'bob', 'alice', 0);
    }

    #[Test]
    public function aLockedLedgerAcceptsNoFacts(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $id  = $h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol')->id;
        self::assertSame(LedgerStatus::Locked, $h->ops->lockLedger($ref, Harness::as('host'))->status);
        foreach ([
            static fn (): OperationResult => $h->expense($ref, 'alice', 100, 'alice'),
            static fn (): OperationResult => $h->ops->voidExpense($ref, new ExpenseId($id), 1, null, null, Harness::as('alice')),
            static fn (): OperationResult => $h->settle($ref, 'bob', 'alice', 100),
        ] as $call) {
            try {
                $call();
                self::fail('Write accepted on a locked ledger.');
            } catch (LedgerLockedException $e) {
                self::assertSame('SPLIT_009', $e->errorCode());
            }
        }
        self::assertSame(LedgerStatus::Open, $h->ops->unlockLedger($ref, Harness::as('host'))->status);
        $h->settle($ref, 'bob', 'alice', 100);
        self::assertSame(['alice' => 100, 'bob' => 0, 'carol' => -100], $h->nets($ref));
    }

    #[Test]
    public function aCorrectionIsANewRevisionWithOptimisticConcurrency(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $id  = new ExpenseId($h->expense($ref, 'alice', 900, 'alice', 'bob', 'carol')->id);

        $fixed = $h->ops->correctExpense($ref, $id, 1, Harness::equal('alice', 600, 'alice', 'bob'), 'typo', null, Harness::as('alice'));
        self::assertSame(2, $fixed->revision);
        self::assertSame(['alice' => 300, 'bob' => -300, 'carol' => 0], $h->nets($ref));

        try {
            $h->ops->correctExpense($ref, $id, 1, Harness::equal('alice', 500, 'alice', 'bob'), null, null, Harness::as('alice'));
            self::fail('Stale revision accepted.');
        } catch (StaleRevisionException $e) {
            self::assertSame(['currentRevision' => 2], $e->parameters());
            self::assertSame(409, $e->httpStatus());
        }
        $history = $h->queries->history($ref, $id, Harness::as('bob'));
        self::assertSame([1, 2], array_map(static fn (RevisionView $r): int => $r->revision, $history->revisions));
        self::assertSame('typo', $history->revisions[1]->reason);
        self::assertContains('ExpenseCorrectedEvent', $h->events->names());
    }

    #[Test]
    public function aCorrectionMayKeepAMemberWhoLeftButNotAddOne(): void
    {
        $h   = $this->harness(new SplitKitSettings(leaveRequiresZero: false));
        $ref = $h->trip();
        $id  = new ExpenseId($h->expense($ref, 'alice', 900, 'alice', 'bob', 'carol')->id);
        $h->ops->leaveMember($ref, new MemberRef('carol'), Harness::as('host'));

        $h->ops->correctExpense($ref, $id, 1, Harness::equal('alice', 600, 'alice', 'carol'), null, null, Harness::as('alice'));
        self::assertSame(['alice' => 300, 'bob' => 0, 'carol' => -300], $h->nets($ref));

        $h->ops->ensureMember($ref, new MemberRef('dave'), null, Harness::as('host'));
        $h->ops->leaveMember($ref, new MemberRef('dave'), Harness::as('host'));
        $this->expectException(UnknownMemberException::class);
        $h->ops->correctExpense($ref, $id, 2, Harness::equal('alice', 600, 'alice', 'dave'), null, null, Harness::as('alice'));
    }

    #[Test]
    public function aVoidTakesTheExpenseOutOfTheBalances(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $id  = new ExpenseId($h->expense($ref, 'bob', 200, 'alice', 'bob')->id);

        $void = $h->ops->voidExpense($ref, $id, 1, 'duplicate', null, Harness::as('bob'));
        self::assertSame(1, $void->revision);
        self::assertSame(['alice' => 0, 'bob' => 0, 'carol' => 0], $h->nets($ref));
        $view = $h->queries->expense($ref, $id, Harness::as('bob'));
        self::assertSame(ExpenseStatus::Voided, $view->status);
        self::assertSame('duplicate', $view->voidReason);
        self::assertSame('bob', $view->voidedBy);

        foreach ([
            static fn (): OperationResult => $h->ops->voidExpense($ref, $id, 1, null, null, Harness::as('bob')),
            static fn (): OperationResult => $h->ops->correctExpense($ref, $id, 1, Harness::equal('bob', 100, 'bob'), null, null, Harness::as('bob')),
        ] as $call) {
            try {
                $call();
                self::fail('Change of a voided expense accepted.');
            } catch (AlreadyVoidedException $e) {
                self::assertSame('SPLIT_006', $e->errorCode());
            }
        }
    }

    #[Test]
    public function onlyTheCreatorOrThePayerChangesAnExpense(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $id  = new ExpenseId($h->ops->createExpense($ref, Harness::equal('bob', 300, 'alice', 'bob', 'carol'), null, Harness::as('alice'))->id);

        try {
            $h->ops->voidExpense($ref, $id, 1, null, null, Harness::as('carol'));
            self::fail('A participant voided.');
        } catch (AccessDeniedException $e) {
            self::assertSame('ACCESS_002', $e->errorCode());
            self::assertSame(403, $e->httpStatus());
        }
        self::assertSame(2, $h->ops->correctExpense($ref, $id, 1, Harness::equal('bob', 600, 'alice', 'bob', 'carol'), null, null, Harness::as('bob'))->revision);
        self::assertSame(3, $h->ops->correctExpense($ref, $id, 2, Harness::equal('bob', 300, 'alice', 'bob', 'carol'), null, null, Harness::as('alice'))->revision);
    }

    #[Test]
    public function aSettledExpenseIsCorrectedOnlyByAManagerWithAReason(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $id  = new ExpenseId($h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol')->id);
        $h->clock->sleep(60);
        $h->settle($ref, 'bob', 'alice', 100);

        $this->assertDenied(static fn (): OperationResult => $h->ops->correctExpense($ref, $id, 1, Harness::equal('alice', 600, 'alice', 'bob', 'carol'), 'late', null, Harness::as('alice')));
        $this->assertDenied(static fn (): OperationResult => $h->ops->voidExpense($ref, $id, 1, 'late', null, Harness::as('alice')));

        $operator = SplitContext::console(new ActorRef('ops'));
        try {
            $h->ops->correctExpense($ref, $id, 1, Harness::equal('alice', 600, 'alice', 'bob', 'carol'), null, null, $operator);
            self::fail('Correction without a reason accepted.');
        } catch (InvalidValueException $e) {
            self::assertSame(['field' => 'reason'], $e->parameters());
        }
        $h->ops->correctExpense($ref, $id, 1, Harness::equal('alice', 600, 'alice', 'bob', 'carol'), 'receipt', null, $operator);
        self::assertSame(['alice' => 300, 'bob' => -100, 'carol' => -200], $h->nets($ref));
    }

    #[Test]
    public function laterMeansALaterLedgerRevisionNotALaterClock(): void
    {
        $h     = $this->harness();
        $ref   = $h->trip();
        $first = new ExpenseId($h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol')->id);
        $h->settle($ref, 'bob', 'alice', 100);
        // Same clock second as the settlement, but written after it: not a settled expense (Q-SPL-4, QSA-2).
        $second = new ExpenseId($h->expense($ref, 'alice', 90, 'alice', 'bob', 'carol')->id);

        self::assertSame(2, $h->ops->correctExpense($ref, $second, 1, Harness::equal('alice', 60, 'alice', 'bob', 'carol'), null, null, Harness::as('alice'))->revision);
        $this->assertDenied(static fn (): OperationResult => $h->ops->correctExpense($ref, $first, 1, Harness::equal('alice', 600, 'alice', 'bob', 'carol'), 'late', null, Harness::as('alice')));
    }

    #[Test]
    public function aReasonIsOptionalWhenTheHostSaysSo(): void
    {
        $h   = $this->harness(new SplitKitSettings(requireReasonAfterSettlement: false));
        $ref = $h->trip();
        $id  = new ExpenseId($h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol')->id);
        $h->settle($ref, 'bob', 'alice', 100);

        self::assertSame(1, $h->ops->voidExpense($ref, $id, 1, null, null, SplitContext::console(new ActorRef('ops')))->revision);
        self::assertSame(['alice' => -100, 'bob' => 100, 'carol' => 0], $h->nets($ref));
    }

    #[Test]
    public function aSettlementIsCappedByWhatThePairOwes(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');

        try {
            $h->settle($ref, 'bob', 'alice', 101);
            self::fail('Over-settlement accepted.');
        } catch (SettlementExceedsPendingException $e) {
            self::assertSame(100, $e->pendingMinor);
        }
        try {
            $h->settle($ref, 'bob', 'carol', 1);
            self::fail('Settlement to a debtor accepted.');
        } catch (SettlementExceedsPendingException $e) {
            self::assertSame(0, $e->pendingMinor);
        }
        $done = $h->settle($ref, 'bob', 'alice', 100);
        self::assertSame(['alice' => 100, 'bob' => 0, 'carol' => -100], $h->nets($ref));
        $page = $h->queries->settlements($ref, null, 20, Harness::as('bob'));
        self::assertSame($done->id, $page->items[0]->id);
        self::assertSame(SettlementStatus::Recorded, $page->items[0]->status);
    }

    #[Test]
    public function settlementsNeedTwoPartiesAKeyAndAParty(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');

        try {
            $h->settle($ref, 'bob', 'bob', 1);
            self::fail('Same party accepted.');
        } catch (SamePartyException $e) {
            self::assertSame('SPLIT_012', $e->errorCode());
        }
        try {
            $h->ops->recordSettlement($ref, new SettlementInput(new MemberRef('bob'), new MemberRef('alice'), 10), null, Harness::as('bob'));
            self::fail('Missing key accepted.');
        } catch (IdempotencyKeyRequiredException $e) {
            self::assertSame(422, $e->httpStatus());
        }
        foreach (['from' => ['zoe', 'alice'], 'to' => ['bob', 'zoe']] as $role => [$from, $to]) {
            try {
                $h->ops->recordSettlement($ref, new SettlementInput(new MemberRef($from), new MemberRef($to), 10), new IdempotencyKey('x-' . $role), Harness::as('bob'));
                self::fail('Unknown party accepted.');
            } catch (UnknownMemberException $e) {
                self::assertSame(['role' => $role], $e->parameters());
            }
        }
        $this->assertDenied(static fn (): OperationResult => $h->ops->recordSettlement($ref, new SettlementInput(new MemberRef('bob'), new MemberRef('alice'), 10), new IdempotencyKey('k'), Harness::as('carol')));
    }

    #[Test]
    public function aRetriedSettlementIsReplayedNotDoubled(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $first = $h->settle($ref, 'bob', 'alice', 50, 'retry-1');
        $audit = count($h->audit->records);
        $again = $h->settle($ref, 'bob', 'alice', 50, 'retry-1');

        self::assertSame($first->id, $again->id);
        self::assertTrue($again->replayed);
        self::assertSame(['alice' => 150, 'bob' => -50, 'carol' => -100], $h->nets($ref));
        self::assertCount($audit, $h->audit->records);
        self::assertSame('Split operation replayed from its idempotency record.', $h->logger->last()['message']);

        $this->expectException(IdempotencyKeyReusedException::class);
        $h->settle($ref, 'bob', 'alice', 49, 'retry-1');
    }

    #[Test]
    public function expensesAndVoidsAreIdempotentWithAKey(): void
    {
        $h     = $this->harness(new SplitKitSettings(idempotencyRequiredFor: [OperationName::CreateExpense]));
        $ref   = $h->trip();
        $input = Harness::equal('alice', 300, 'alice', 'bob');
        try {
            $h->ops->createExpense($ref, $input, null, Harness::as('alice'));
            self::fail('Missing key accepted.');
        } catch (IdempotencyKeyRequiredException) {
        }
        $one = $h->ops->createExpense($ref, $input, new IdempotencyKey('e1'), Harness::as('alice'));
        $two = $h->ops->createExpense($ref, $input, new IdempotencyKey('e1'), Harness::as('alice'));
        self::assertSame($one->id, $two->id);
        self::assertTrue($two->replayed);
        $v1 = $h->ops->voidExpense($ref, new ExpenseId($one->id), 1, null, new IdempotencyKey('v1'), Harness::as('alice'));
        $v2 = $h->ops->voidExpense($ref, new ExpenseId($one->id), 1, null, new IdempotencyKey('v1'), Harness::as('alice'));
        self::assertSame($v1->id, $v2->id);
        self::assertTrue($v2->replayed);
        $c1 = $h->ops->createExpense($ref, $input, new IdempotencyKey('e2'), Harness::as('alice'));
        $k1 = $h->ops->correctExpense($ref, new ExpenseId($c1->id), 1, Harness::equal('alice', 400, 'alice', 'bob'), null, new IdempotencyKey('c1'), Harness::as('alice'));
        $k2 = $h->ops->correctExpense($ref, new ExpenseId($c1->id), 1, Harness::equal('alice', 400, 'alice', 'bob'), null, new IdempotencyKey('c1'), Harness::as('alice'));
        self::assertSame(2, $k2->revision);
        self::assertTrue($k2->replayed);
        self::assertFalse($k1->replayed);
        self::assertSame(['alice' => 200, 'bob' => -200, 'carol' => 0], $h->nets($ref));
    }

    #[Test]
    public function aSettlementIsVoidedByItsRecorderInsideTheWindow(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $one = new SettlementId($h->settle($ref, 'bob', 'alice', 100, 's1')->id);
        $two = new SettlementId($h->settle($ref, 'carol', 'alice', 100, 's2')->id);

        $this->assertDenied(static fn (): OperationResult => $h->ops->voidSettlement($ref, $one, null, null, Harness::as('alice')));
        $h->ops->voidSettlement($ref, $one, 'wrong person', null, Harness::as('bob'));
        self::assertSame(['alice' => 100, 'bob' => -100, 'carol' => 0], $h->nets($ref));
        try {
            $h->ops->voidSettlement($ref, $one, null, null, Harness::as('bob'));
            self::fail('Double void accepted.');
        } catch (AlreadyVoidedException) {
        }
        $h->clock->sleep(86_401);
        $this->assertDenied(static fn (): OperationResult => $h->ops->voidSettlement($ref, $two, null, null, Harness::as('carol')));
        $h->ops->voidSettlement($ref, $two, null, null, SplitContext::console(new ActorRef('ops')));
        self::assertSame(['alice' => 200, 'bob' => -100, 'carol' => -100], $h->nets($ref));
        try {
            $h->ops->voidSettlement($ref, new SettlementId('00000000-0000-7000-8000-999999999999'), null, null, Harness::as('bob'));
            self::fail('Unknown settlement accepted.');
        } catch (FactNotFoundException $e) {
            self::assertSame(['kind' => 'settlement'], $e->parameters());
            self::assertSame(404, $e->httpStatus());
        }
        $three = new SettlementId($h->settle($ref, 'bob', 'alice', 50, 's3')->id);
        $h->ops->lockLedger($ref, Harness::as('host'));
        $this->expectException(LedgerLockedException::class);
        $h->ops->voidSettlement($ref, $three, null, null, Harness::as('bob'));
    }

    #[Test]
    public function membersJoinLeaveRejoinAndRename(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $h->expense($ref, 'alice', 200, 'alice', 'bob');

        $again = $h->ops->ensureMember($ref, new MemberRef('alice'), 'ignored', Harness::as('host'));
        self::assertNull($again->label);
        self::assertSame('Alice', $h->ops->renameMember($ref, new MemberRef('alice'), 'Alice', Harness::as('host'))->label);
        try {
            $h->ops->leaveMember($ref, new MemberRef('bob'), Harness::as('host'));
            self::fail('Leave with a balance accepted.');
        } catch (MemberHasBalanceException $e) {
            self::assertSame(['netMinor' => -100], $e->parameters());
        }
        self::assertSame(MemberStatus::Left, $h->ops->leaveMember($ref, new MemberRef('carol'), Harness::as('host'))->status);
        self::assertSame(MemberStatus::Left, $h->ops->leaveMember($ref, new MemberRef('carol'), Harness::as('host'))->status);
        self::assertSame(MemberStatus::Active, $h->ops->ensureMember($ref, new MemberRef('carol'), null, Harness::as('host'))->status);
        foreach ([
            static fn (): MemberBalance => $h->ops->renameMember($ref, new MemberRef('zoe'), 'Z', Harness::as('host')),
            static fn (): MemberBalance => $h->ops->leaveMember($ref, new MemberRef('zoe'), Harness::as('host')),
        ] as $call) {
            try {
                $call();
                self::fail('Unknown member accepted.');
            } catch (UnknownMemberException) {
            }
        }
        self::assertContains('MemberLeftEvent', $h->events->names());
    }

    #[Test]
    public function aLedgerHoldsAtMostTheConfiguredMembers(): void
    {
        $h = $this->harness(new SplitKitSettings(maxMembersPerLedger: 2));
        $this->expectException(LedgerFullException::class);
        $h->trip('alice', 'bob', 'carol');
    }

    #[Test]
    public function theCurrencyChangesOnlyWhileTheLedgerIsEmpty(): void
    {
        $h    = $this->harness();
        $ref  = $h->trip();
        $view = $h->ops->changeLedgerCurrency($ref, new CurrencyCode('JPY'), new MinorUnits(0), Harness::as('host'));
        self::assertSame('JPY', $view->currency);
        self::assertSame(0, $view->minorUnits);
        self::assertSame($view->revision, $h->queries->ledger($ref, Harness::as('alice'))->revision);

        $h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $this->expectException(CurrencyChangeRefusedException::class);
        $h->ops->changeLedgerCurrency($ref, new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));
    }

    #[Test]
    public function freeTextIsRedactedOnRequest(): void
    {
        $h       = $this->harness();
        $ref     = $h->trip();
        $input   = new ExpenseInput(new MemberRef('alice'), 200, SplitMode::Equal, [new ParticipantInput(new MemberRef('alice')), new ParticipantInput(new MemberRef('bob'))], 'Dinner at a friend', '2026-11-30', 'receipt-7');
        $expense = new ExpenseId($h->ops->createExpense($ref, $input, null, Harness::as('alice'))->id);
        $h->ops->voidExpense($ref, $expense, 1, 'private reason', null, Harness::as('alice'));
        $h->expense($ref, 'alice', 200, 'alice', 'bob');
        $settlement = new SettlementId($h->ops->recordSettlement($ref, new SettlementInput(new MemberRef('bob'), new MemberRef('alice'), 50, 'cash at home'), new IdempotencyKey('n'), Harness::as('bob'))->id);

        $h->ops->redactText($ref, $expense, Harness::as('host'));
        $h->ops->redactText($ref, $settlement, Harness::as('host'));

        $view = $h->queries->expense($ref, $expense, Harness::as('alice'));
        self::assertNull($view->current->label);
        self::assertNull($view->voidReason);
        self::assertSame('receipt-7', $view->current->externalRef);
        self::assertSame('2026-11-30', $view->current->occurredOn);
        self::assertNull($h->queries->settlements($ref, null, 20, Harness::as('bob'))->items[0]->note);
        self::assertContains('redact_text', $h->audit->operations());

        foreach ([new ExpenseId('00000000-0000-7000-8000-999999999999'), new SettlementId('00000000-0000-7000-8000-999999999999')] as $missing) {
            try {
                $h->ops->redactText($ref, $missing, Harness::as('host'));
                self::fail('Unknown fact accepted.');
            } catch (FactNotFoundException) {
            }
        }
        $this->assertDenied(static fn () => $h->ops->redactText($ref, $expense, SplitContext::http(new ActorRef('alice'))));
    }

    #[Test]
    public function erasurePseudonymisesAndKeepsTheAmounts(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $h->expense($ref, 'bob', 300, 'alice', 'bob', 'carol');
        $h->settle($ref, 'alice', 'bob', 100, 'pay');
        $other = new LedgerRef('flat');
        $h->ops->ensureLedger($other, new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));
        $h->ops->ensureMember($other, new MemberRef('bob'), 'Bob', Harness::as('host'));

        $report = $h->ops->eraseMember(new MemberRef('bob'), null, Harness::as('host'));
        self::assertSame(2, $report->done);
        self::assertTrue($report->complete);

        $nets = $h->nets($ref);
        self::assertArrayNotHasKey('bob', $nets);
        self::assertSame([0, -100], [$nets['alice'], $nets['carol']]);
        self::assertSame(0, array_sum($nets));
        $pseudonym = array_values(array_diff(array_keys($nets), ['alice', 'carol']))[0];
        self::assertStringStartsWith('erased:', $pseudonym);
        $expense = $h->queries->expenses($ref, null, 20, Harness::as('alice'))->items[0];
        self::assertSame($pseudonym, $expense->createdBy);
        self::assertSame($pseudonym, $expense->current->payerRef);
        self::assertSame([], $h->queries->exportMemberData(new MemberRef('bob'), Harness::as('host')));
        self::assertFalse($h->ops->eraseMemberInLedger($ref, new MemberRef('bob'), null, Harness::as('host')));
        self::assertContains('MemberErasedEvent', $h->events->names());
    }

    #[Test]
    public function erasureRemovesTheMembersIdempotencyRecordsUnderItsActorAlias(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $h->ops->recordSettlement($ref, new SettlementInput(new MemberRef('bob'), new MemberRef('alice'), 100), new IdempotencyKey('k'), Harness::as('bob'));
        self::assertSame(1, $h->idempotencyCount());

        $h->ops->eraseMember(new MemberRef('bob'), new ActorRef('bob'), Harness::as('host'));
        self::assertSame(0, $h->idempotencyCount());
    }

    #[Test]
    public function erasureStopsWithAPartialReportAfterTheFirstLedger(): void
    {
        $h = $this->harness(wrapWriter: static fn (WriteRunnerInterface $inner): FailingWriteRunner => new FailingWriteRunner($inner));
        foreach (['a1', 'a2'] as $name) {
            $h->ops->ensureLedger(new LedgerRef($name), new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));
            $h->ops->ensureMember(new LedgerRef($name), new MemberRef('bob'), null, Harness::as('host'));
        }
        assert($h->writer instanceof FailingWriteRunner);
        $h->writer->failOn = [6];
        $report            = $h->ops->eraseMember(new MemberRef('bob'), null, Harness::as('host'));
        self::assertSame(1, $report->done);
        self::assertFalse($report->complete);
        self::assertSame('CONFLICT_002', $report->failureCode);

        $h->writer->failOn = [7];
        $this->expectException(ConcurrencyConflict::class);
        $h->ops->eraseMember(new MemberRef('bob'), null, Harness::as('host'));
    }

    #[Test]
    public function aPurgedLedgerIsGone(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $id  = new ExpenseId($h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol')->id);
        $h->ops->correctExpense($ref, $id, 1, Harness::equal('alice', 600, 'alice', 'bob', 'carol'), null, null, Harness::as('alice'));
        $h->settle($ref, 'bob', 'alice', 100);

        $report = $h->ops->purgeLedger($ref, Harness::as('host'));
        self::assertTrue($report->complete);
        self::assertGreaterThan(5, $report->done);
        self::assertSame([], $h->store->ledgerIds(null, 10));
        self::assertContains('purge_ledger', $h->audit->operations());
        $this->expectException(LedgerNotFoundException::class);
        $h->queries->ledger($ref, Harness::as('host'));
    }

    #[Test]
    public function aPurgeStopsWithAPartialReport(): void
    {
        $h   = $this->harness(wrapWriter: static fn (WriteRunnerInterface $inner): FailingWriteRunner => new FailingWriteRunner($inner));
        $ref = $h->trip();
        $h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        assert($h->writer instanceof FailingWriteRunner);
        $h->writer->failOn = [8];
        $report            = $h->ops->purgeLedger($ref, SplitContext::console(new ActorRef('ops')));
        self::assertFalse($report->complete);
        self::assertSame('CONFLICT_002', $report->failureCode);
        self::assertSame('Split ledger purge stopped; run it again to resume.', $h->logger->last()['message']);
        $this->expectException(LedgerNotFoundException::class);
        $h->ops->ensureLedger($ref, new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));
    }

    #[Test]
    public function aPurgeThatCannotStartRethrows(): void
    {
        $h   = $this->harness(wrapWriter: static fn (WriteRunnerInterface $inner): FailingWriteRunner => new FailingWriteRunner($inner));
        $ref = $h->trip();
        assert($h->writer instanceof FailingWriteRunner);
        $h->writer->failOn = [5];
        $this->expectException(ConcurrencyConflict::class);
        $h->ops->purgeLedger($ref, Harness::as('host'));
    }

    #[Test]
    public function aLedgerBeingPurgedAnswersNotFound(): void
    {
        $h   = $this->harness(wrapWriter: static fn (WriteRunnerInterface $inner): FailingWriteRunner => new FailingWriteRunner($inner));
        $ref = $h->trip();
        assert($h->writer instanceof FailingWriteRunner);
        $h->writer->failOn = [6];
        try {
            $h->ops->purgeLedger($ref, Harness::as('host'));
        } catch (ConcurrencyConflict) {
        }
        foreach ([
            static fn (): OperationResult => $h->expense($ref, 'alice', 1, 'alice'),
            static fn (): LedgerView => $h->ops->lockLedger($ref, Harness::as('host')),
            static fn (): BalanceView => $h->queries->balances($ref, Harness::as('host')),
        ] as $call) {
            try {
                $call();
                self::fail('A ledger being purged answered.');
            } catch (LedgerNotFoundException $e) {
                self::assertSame('SPLIT_001', $e->errorCode());
            }
        }
        self::assertSame([], $h->queries->exportMemberData(new MemberRef('alice'), Harness::as('host')));
        self::assertSame(0, $h->ops->eraseMember(new MemberRef('alice'), null, Harness::as('host'))->done);
        self::assertSame([], $h->maintenance->verify(null, false, Harness::as('host')));
    }

    #[Test]
    public function aWriteBetweenLookupAndLockSeesThePurge(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $h->access->addListener(SplitKitEvents::ACCESS_CHECK, static function (SplitAccessCheckEvent $event) use ($h): void {
            if ($event->action->value === 'SPLIT_VIEW' && $event->actor->value === 'alice') {
                $ledger = $h->store->findLedger(new LedgerRef('trip'));
                assert($ledger instanceof Ledger);
                $h->store->updateLedger($ledger->with(status: LedgerStatus::Purging));
            }
        });
        $this->expectException(LedgerNotFoundException::class);
        $h->expense($ref, 'alice', 1, 'alice');
    }

    #[Test]
    public function strangersDoNotSeeTheLedger(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        try {
            $h->expense($ref, 'mallory', 100, 'alice');
            self::fail('Stranger wrote.');
        } catch (AccessDeniedException $e) {
            self::assertSame('ACCESS_001', $e->errorCode());
            self::assertSame(404, $e->httpStatus());
            self::assertSame(4, $e->exitCode());
        }
        $this->expectException(AccessDeniedException::class);
        $h->queries->balances($ref, Harness::as('mallory'));
    }

    #[Test]
    public function aCallWithoutActorIsRefused(): void
    {
        $h = $this->harness();
        $this->expectException(AccessDeniedException::class);
        $h->ops->ensureLedger(new LedgerRef('x'), new CurrencyCode('EUR'), new MinorUnits(2));
    }

    #[Test]
    public function theActorResolverSuppliesTheActorOfHttpCalls(): void
    {
        $h   = $this->harness(actors: new FixedActorResolver('alice'));
        $ref = $h->trip();
        $h->ops->createExpense($ref, Harness::equal('alice', 100, 'alice', 'bob'));
        self::assertSame(-50, $h->nets($ref)['bob']);
    }

    #[Test]
    public function anAccessListenerMayDeny(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $h->access->addListener(SplitKitEvents::ACCESS_CHECK, static function (SplitAccessCheckEvent $event): void {
            if ($event->action->value === 'SPLIT_EXPENSE_CREATE') {
                $event->deny();
                $event->grant();
            }
        });
        $this->assertDenied(static fn (): OperationResult => $h->expense($ref, 'alice', 100, 'alice'));
        self::assertSame(['alice' => 0, 'bob' => 0, 'carol' => 0], $h->nets($ref));
    }

    #[Test]
    public function aFailingAuditSinkNeverUndoesTheWrite(): void
    {
        $h              = $this->harness();
        $ref            = $h->trip();
        $h->audit->fail = true;
        $h->expense($ref, 'alice', 100, 'alice', 'bob');
        $h->ops->ensureLedger(new LedgerRef('second'), new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));

        self::assertSame(-50, $h->nets($ref)['bob']);
        self::assertSame('Split audit sink failed after a committed write.', $h->logger->last()['message']);
    }

    #[Test]
    public function aNoOpWriteDoesNotBumpTheRevision(): void
    {
        $h      = $this->harness();
        $ref    = $h->trip();
        $before = $h->queries->ledger($ref, Harness::as('alice'))->revision;
        $h->ops->ensureMember($ref, new MemberRef('alice'), null, Harness::as('host'));
        self::assertSame($before, $h->queries->ledger($ref, Harness::as('alice'))->revision);
    }

    /**
     * @param callable(): mixed $call
     */
    private function assertDenied(callable $call): void
    {
        try {
            $call();
            self::fail('Access granted.');
        } catch (AccessDeniedException $e) {
            self::assertSame('ACCESS_002', $e->errorCode());
        }
    }

    /**
     * The harness under test (the database suite runs the same tests on the DBAL store).
     */
    protected function harness(SplitKitSettings $settings = new SplitKitSettings(), ?CurrencyExponentProviderInterface $exponents = null, ?Closure $wrapWriter = null, ?SplitActorResolverInterface $actors = null): Harness
    {
        return new Harness($settings, $exponents, $wrapWriter, $actors);
    }
}

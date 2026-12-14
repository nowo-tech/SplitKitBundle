<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Unit\Application;

use Closure;
use LogicException;
use Nowo\SplitKitBundle\Application\SplitContext;
use Nowo\SplitKitBundle\Application\View\ExpenseHistory;
use Nowo\SplitKitBundle\Application\View\ExpenseView;
use Nowo\SplitKitBundle\Application\View\MemberBalance;
use Nowo\SplitKitBundle\Domain\Config\SplitKitSettings;
use Nowo\SplitKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\SplitKitBundle\Domain\Exception\FactNotFoundException;
use Nowo\SplitKitBundle\Domain\Exception\LedgerNotFoundException;
use Nowo\SplitKitBundle\Domain\Ledger\Ledger;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\ExpenseId;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\LedgerStatus;
use Nowo\SplitKitBundle\Domain\Model\MemberId;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Domain\Model\SettlementId;
use Nowo\SplitKitBundle\Domain\Port\CurrencyExponentProviderInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitActorResolverInterface;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Event\SplitAccessCheckEvent;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Event\SplitKitEvents;
use Nowo\SplitKitBundle\Tests\Fixtures\Harness;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class QueriesAndMaintenanceTest extends TestCase
{
    #[Test]
    public function balancesComeWithMinimumTransfers(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $h->expense($ref, 'alice', 900, 'alice', 'bob', 'carol');
        $view = $h->queries->balances($ref, Harness::as('bob'));

        self::assertSame('trip', $view->ledgerRef);
        self::assertSame('EUR', $view->currency);
        self::assertSame(2, $view->minorUnits);
        self::assertSame(['alice', 'bob', 'carol'], array_map(static fn (MemberBalance $b): string => $b->memberRef, $view->balances));
        self::assertSame('sk-min-1', $view->suggested->algorithm);
        self::assertCount(2, $view->suggested->transfers);
    }

    #[Test]
    public function oneSettlementAndTheLaterSettlementFlagsOfExpenses(): void
    {
        $h      = $this->harness();
        $ref    = $h->trip();
        $before = $h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $fresh  = $h->queries->expense($ref, new ExpenseId($before->id), Harness::as('bob'));
        self::assertFalse($fresh->hasLaterSettlement);
        self::assertFalse($fresh->reasonRequired);
        self::assertGreaterThan(0, $fresh->ledgerRevision);

        $settled = $h->settle($ref, 'bob', 'alice', 100);
        $after   = $h->expense($ref, 'bob', 60, 'alice', 'bob', 'carol');

        $view = $h->queries->settlement($ref, new SettlementId($settled->id), Harness::as('carol'));
        self::assertSame($settled->id, $view->id);
        self::assertSame(['bob', 'alice', 100], [$view->fromRef, $view->toRef, $view->amountMinor]);
        self::assertSame($settled->revision, $view->ledgerRevision);
        self::assertSame($view->id, $h->queries->settlements($ref, null, 10, Harness::as('carol'))->items[0]->id);

        $old = $h->queries->expense($ref, new ExpenseId($before->id), Harness::as('bob'));
        self::assertTrue($old->hasLaterSettlement);
        self::assertTrue($old->reasonRequired);
        self::assertSame($fresh->ledgerRevision, $old->ledgerRevision);
        $page = $h->queries->expenses($ref, null, 10, Harness::as('bob'))->items;
        self::assertSame([$after->id => false, $before->id => true], [$page[0]->id => $page[0]->hasLaterSettlement, $page[1]->id => $page[1]->hasLaterSettlement]);
        self::assertTrue($h->queries->history($ref, new ExpenseId($before->id), Harness::as('bob'))->expense->hasLaterSettlement);

        // Without `audit.require_reason_after_settlement` the flag stays, no reason is required.
        $lax = $this->harness(new SplitKitSettings(requireReasonAfterSettlement: false));
        $ref = $lax->trip();
        $id  = $lax->expense($ref, 'alice', 300, 'alice', 'bob', 'carol')->id;
        $lax->settle($ref, 'bob', 'alice', 100);
        $view = $lax->queries->expense($ref, new ExpenseId($id), Harness::as('bob'));
        self::assertTrue($view->hasLaterSettlement);
        self::assertFalse($view->reasonRequired);

        // A voided settlement is no later settlement.
        $voidable = $this->harness();
        $ref      = $voidable->trip();
        $id       = $voidable->expense($ref, 'alice', 300, 'alice', 'bob', 'carol')->id;
        $s        = $voidable->settle($ref, 'bob', 'alice', 100);
        $voidable->ops->voidSettlement($ref, new SettlementId($s->id), null, null, Harness::as('bob'));
        self::assertFalse($voidable->queries->expense($ref, new ExpenseId($id), Harness::as('bob'))->hasLaterSettlement);
    }

    #[Test]
    public function anUnknownSettlementIsNotFound(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $this->expectException(FactNotFoundException::class);
        $h->queries->settlement($ref, new SettlementId('00000000-0000-7000-8000-999999999999'), Harness::as('bob'));
    }

    #[Test]
    public function theGreedyPlanIsUsedAboveTheConfiguredThreshold(): void
    {
        $h   = $this->harness(new SplitKitSettings(exactMaxMembers: 0));
        $ref = $h->trip();
        $h->expense($ref, 'alice', 900, 'alice', 'bob', 'carol');
        self::assertFalse($h->queries->balances($ref, Harness::as('bob'))->suggested->minimal);
    }

    #[Test]
    public function expensesAndSettlementsArePagedNewestFirst(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $ids = [];
        for ($i = 1; $i <= 5; ++$i) {
            $ids[] = $h->expense($ref, 'alice', 100 * $i, 'alice', 'bob')->id;
            $h->clock->sleep(1);
        }
        $first = $h->queries->expenses($ref, null, 2, Harness::as('bob'));
        self::assertSame([$ids[4], $ids[3]], array_map(static fn (object $e): string => $e->id, $first->items));
        self::assertSame($ids[3], $first->next);
        $second = $h->queries->expenses($ref, new ExpenseId($first->next), 2, Harness::as('bob'));
        self::assertSame([$ids[2], $ids[1]], array_map(static fn (object $e): string => $e->id, $second->items));
        $last = $h->queries->expenses($ref, new ExpenseId((string) $second->next), 2, Harness::as('bob'));
        self::assertSame([$ids[0]], array_map(static fn (object $e): string => $e->id, $last->items));
        self::assertNull($last->next);
        self::assertSame([], $h->queries->expenses($ref, new ExpenseId('00000000-0000-7000-8000-999999999999'), 2, Harness::as('bob'))->items);

        $s1 = $h->settle($ref, 'bob', 'alice', 10, 'a');
        $h->clock->sleep(1);
        $s2   = $h->settle($ref, 'bob', 'alice', 10, 'b');
        $page = $h->queries->settlements($ref, null, 1, Harness::as('alice'));
        self::assertSame($s2->id, $page->items[0]->id);
        self::assertSame($s2->id, $page->next);
        self::assertSame('bob', $page->items[0]->fromRef);
        self::assertSame([], $h->queries->settlements($ref, new SettlementId('00000000-0000-7000-8000-999999999999'), 5, Harness::as('alice'))->items);
        self::assertSame([$s1->id], array_map(static fn (object $s): string => $s->id, $h->queries->settlements($ref, new SettlementId($page->next), 0, Harness::as('alice'))->items));
    }

    #[Test]
    public function unknownExpensesAreNotFound(): void
    {
        $h       = $this->harness();
        $ref     = $h->trip();
        $missing = new ExpenseId('00000000-0000-7000-8000-999999999999');
        foreach ([static fn (): ExpenseView => $h->queries->expense($ref, $missing, Harness::as('bob')), static fn (): ExpenseHistory => $h->queries->history($ref, $missing, Harness::as('bob'))] as $call) {
            try {
                $call();
                self::fail('Unknown expense found.');
            } catch (FactNotFoundException) {
            }
        }
        $this->expectException(LedgerNotFoundException::class);
        $h->queries->ledger(new LedgerRef('nowhere'), Harness::as('bob'));
    }

    #[Test]
    public function memberDataExportsEveryLedgerOfTheMember(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $h->expense($ref, 'alice', 900, 'alice', 'bob', 'carol');
        $h->expense($ref, 'carol', 100, 'carol');
        $h->settle($ref, 'bob', 'alice', 100);
        $h->settle($ref, 'carol', 'alice', 100, 'k2');
        $h->ops->ensureLedger(new LedgerRef('empty'), new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));

        $export = $h->queries->exportMemberData(new MemberRef('bob'), Harness::as('host'));
        self::assertCount(1, $export);
        self::assertSame('trip', $export[0]->ledger->ref);
        self::assertSame(-200, $export[0]->member->netMinor);
        self::assertCount(1, $export[0]->revisions);
        self::assertCount(1, $export[0]->settlements);
        $this->expectException(AccessDeniedException::class);
        $h->queries->exportMemberData(new MemberRef('bob'), SplitContext::http(new ActorRef('bob')));
    }

    #[Test]
    public function verifyFindsAndRepairsDrift(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $h->ops->ensureLedger(new LedgerRef('other'), new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));
        $bob = null;
        foreach ($h->store->members($h->store->findLedger($ref)->id ?? throw new LogicException()) as $member) {
            if ($member->ref->value === 'bob') {
                $bob = $member->id;
            }
        }
        self::assertInstanceOf(MemberId::class, $bob);
        $clean = $h->maintenance->verify(null, false, SplitContext::console());
        self::assertCount(2, $clean);
        self::assertFalse($clean[0]->hasDrift());

        $h->corruptNet($bob, 5);
        $report = $h->maintenance->verify($ref, false, SplitContext::console())[0];
        self::assertSame(['bob' => ['stored' => 5, 'expected' => -100]], $report->drift);
        self::assertFalse($report->repaired);

        $fixed = $h->maintenance->verify($ref, true, SplitContext::console(new ActorRef('ops')))[0];
        self::assertTrue($fixed->repaired);
        self::assertSame(-100, $h->nets($ref)['bob']);
        self::assertContains('repair', $h->audit->operations());
        self::assertFalse($h->maintenance->verify($ref, true, SplitContext::console())[0]->hasDrift());

        // A failing audit sink after a committed repair is logged; the repair is still reported (QSA-7).
        $h->corruptNet($bob, 7);
        $h->audit->fail = true;
        self::assertTrue($h->maintenance->verify($ref, true, SplitContext::console(new ActorRef('ops')))[0]->repaired);
        $h->audit->fail = false;
        self::assertSame(-100, $h->nets($ref)['bob']);
        self::assertSame('Split audit sink failed after a committed write.', $h->logger->last()['message']);

        $this->expectException(AccessDeniedException::class);
        $h->maintenance->verify($ref, false, SplitContext::http(new ActorRef('alice')));
    }

    #[Test]
    public function verifySkipsALedgerPurgedMeanwhile(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $h->access->addListener(SplitKitEvents::ACCESS_CHECK, static function (SplitAccessCheckEvent $event) use ($h): void {
            $ledger = $h->store->findLedger(new LedgerRef('trip'));
            if ($ledger instanceof Ledger) {
                $h->store->updateLedger($ledger->with(status: LedgerStatus::Purging));
            }
        });
        $this->expectException(LedgerNotFoundException::class);
        $h->maintenance->verify($ref, false, SplitContext::console());
    }

    #[Test]
    public function idempotencyRecordsArePurgedOnlyWithATtl(): void
    {
        $h   = $this->harness();
        $ref = $h->trip();
        $h->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $h->settle($ref, 'bob', 'alice', 10);
        self::assertSame(0, $h->maintenance->purgeIdempotency());

        $ttl = $this->harness(new SplitKitSettings(idempotencyTtlSeconds: SplitKitSettings::MIN_IDEMPOTENCY_TTL));
        $ref = $ttl->trip();
        $ttl->expense($ref, 'alice', 300, 'alice', 'bob', 'carol');
        $ttl->settle($ref, 'bob', 'alice', 10);
        self::assertSame(0, $ttl->maintenance->purgeIdempotency());
        $ttl->clock->sleep(SplitKitSettings::MIN_IDEMPOTENCY_TTL + 1);
        self::assertSame(1, $ttl->maintenance->purgeIdempotency());
        self::assertSame(0, $ttl->idempotencyCount());
    }

    /**
     * The harness under test (the database suite runs the same tests on the DBAL store).
     */
    protected function harness(SplitKitSettings $settings = new SplitKitSettings(), ?CurrencyExponentProviderInterface $exponents = null, ?Closure $wrapWriter = null, ?SplitActorResolverInterface $actors = null): Harness
    {
        return new Harness($settings, $exponents, $wrapWriter, $actors);
    }
}

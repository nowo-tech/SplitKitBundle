<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Unit\Testing;

use DateTimeImmutable;
use LogicException;
use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Ledger\Ledger;
use Nowo\SplitKitBundle\Domain\Ledger\Member;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\Channel;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\ExpenseId;
use Nowo\SplitKitBundle\Domain\Model\LedgerId;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\LedgerStatus;
use Nowo\SplitKitBundle\Domain\Model\MemberId;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\MemberStatus;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Domain\Model\Revision;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Testing\Support\GrantAllGate;
use Nowo\SplitKitBundle\Testing\Support\InMemoryLedgerStore;
use Nowo\SplitKitBundle\Testing\Support\InMemoryWriteRunner;
use Nowo\SplitKitBundle\Testing\Support\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TestingSupportTest extends TestCase
{
    #[Test]
    public function theInMemoryRunnerRestoresTheStoreOnFailure(): void
    {
        $store  = new InMemoryLedgerStore();
        $runner = new InMemoryWriteRunner($store);
        $ids    = new SequentialIdGenerator();
        $now    = new DateTimeImmutable('2026-12-01 10:00:00');
        $ledger = new Ledger(new LedgerId($ids->next()), new LedgerRef('t'), new CurrencyCode('EUR'), new MinorUnits(2), LedgerStatus::Open, Revision::first(), $now, $now);

        self::assertTrue($runner->write(static fn (): bool => $store->insertLedger($ledger)));
        try {
            $runner->write(static function () use ($store, $ledger, $now, $ids): never {
                $store->insertMember(new Member(new MemberId($ids->next()), $ledger->id, new MemberRef('a'), null, MemberStatus::Active, 0, $now));
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }
        self::assertSame([], $store->members($ledger->id));
        self::assertFalse($store->insertLedger($ledger));
        self::assertSame('00000000-0000-7000-8000-000000000003', $ids->next());

        $store->insertMember(new Member(new MemberId($ids->next()), $ledger->id, new MemberRef('a'), null, MemberStatus::Active, 0, $now));
        self::assertNull($store->findExpense(new LedgerId('00000000-0000-7000-8000-000000000099'), new ExpenseId('00000000-0000-7000-8000-000000000098')));
        $this->expectException(LogicException::class);
        $store->insertMember(new Member(new MemberId($ids->next()), $ledger->id, new MemberRef('a'), null, MemberStatus::Active, 0, $now));
    }

    #[Test]
    public function theGrantAllGateGrants(): void
    {
        self::assertTrue((new GrantAllGate())->isGranted(SplitAction::ManageLedger, new LedgerRef('x'), new SplitSubject(), Channel::Http, new ActorRef('a')));
    }
}

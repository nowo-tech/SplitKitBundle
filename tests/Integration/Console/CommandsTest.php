<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\Console;

use Nowo\SplitKitBundle\Application\SplitOperations;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Tests\Fixtures\Harness;
use Nowo\SplitKitBundle\Tests\Integration\Kernel\KernelTestCase;
use PHPUnit\Framework\Attributes\Test;

use const JSON_THROW_ON_ERROR;

final class CommandsTest extends KernelTestCase
{
    #[Test]
    public function ledgerShowPrintsBalancesAndTransfers(): void
    {
        $this->trip();
        $table = $this->command('nowo:split-kit:ledger:show', ['ledgerRef' => 'trip']);
        self::assertSame(0, $table->getStatusCode());
        self::assertStringContainsString('alice', $table->getDisplay());
        self::assertStringContainsString('sk-min-1', $table->getDisplay());

        $json = $this->command('nowo:split-kit:ledger:show', ['ledgerRef' => 'trip', '--format' => 'json']);
        $data = json_decode($json->getDisplay(), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('trip', $data['ledgerRef']);
        self::assertIsArray($data['suggested']);
        self::assertSame([['fromRef' => 'bob', 'toRef' => 'alice', 'amountMinor' => 150]], $data['suggested']['transfers']);

        $bad = $this->command('nowo:split-kit:ledger:show', ['ledgerRef' => 'trip', '--format' => 'xml']);
        self::assertSame(2, $bad->getStatusCode());
        self::assertStringContainsString('[SPLIT_014]', $bad->getErrorOutput());
        $missing = $this->command('nowo:split-kit:ledger:show', ['ledgerRef' => 'nowhere']);
        self::assertSame(2, $missing->getStatusCode());
        self::assertStringContainsString('[SPLIT_001] The ledger does not exist or is not visible.', $missing->getErrorOutput());
    }

    #[Test]
    public function verifyReportsAndRepairsDrift(): void
    {
        $this->trip();
        self::assertSame(0, $this->command('nowo:split-kit:verify')->getStatusCode());
        $this->connection()->executeStatement("UPDATE nowo_split_member SET net_minor = 7 WHERE member_ref = 'bob'");

        $found = $this->command('nowo:split-kit:verify', ['ledgerRef' => 'trip']);
        self::assertSame(8, $found->getStatusCode());
        self::assertStringContainsString('trip bob: stored 7, expected -150', $found->getDisplay());
        self::assertSame(2, $this->command('nowo:split-kit:verify', ['--repair' => true])->getStatusCode());
        $fixed = $this->command('nowo:split-kit:verify', ['--repair' => true, '--actor' => 'ops']);
        self::assertSame(0, $fixed->getStatusCode());
        self::assertStringContainsString('(repaired)', $fixed->getDisplay());
        self::assertSame(0, $this->command('nowo:split-kit:verify', ['ledgerRef' => 'trip'])->getStatusCode());
    }

    #[Test]
    public function memberEraseNeedsConfirmationAndAnActor(): void
    {
        $this->trip();
        self::assertSame(2, $this->command('nowo:split-kit:member:erase', ['memberRef' => 'bob', '--actor' => 'ops'])->getStatusCode());
        self::assertSame(2, $this->command('nowo:split-kit:member:erase', ['memberRef' => 'bob', '--yes' => true])->getStatusCode());
        $done = $this->command('nowo:split-kit:member:erase', ['memberRef' => 'bob', '--yes' => true, '--actor' => 'ops', '--actor-ref' => 'bob']);
        self::assertSame(0, $done->getStatusCode());
        self::assertStringContainsString('Member erased in 1 ledger(s).', $done->getDisplay());
        self::assertStringNotContainsString('bob', $this->command('nowo:split-kit:ledger:show', ['ledgerRef' => 'trip'])->getDisplay());
    }

    #[Test]
    public function ledgerPurgeDeletesEverything(): void
    {
        $this->trip();
        self::assertSame(2, $this->command('nowo:split-kit:ledger:purge', ['ledgerRef' => 'trip', '--actor' => 'ops'])->getStatusCode());
        $done = $this->command('nowo:split-kit:ledger:purge', ['ledgerRef' => 'trip', '--yes' => true, '--actor' => 'ops']);
        self::assertSame(0, $done->getStatusCode());
        self::assertStringContainsString('row(s) deleted.', $done->getDisplay());
        self::assertEquals(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM nowo_split_member'));
        self::assertSame(2, $this->command('nowo:split-kit:ledger:purge', ['ledgerRef' => 'trip', '--yes' => true, '--actor' => 'ops'])->getStatusCode());
    }

    #[Test]
    public function idempotencyPurgeHonoursTheTtl(): void
    {
        $this->boot();
        $none = $this->command('nowo:split-kit:idempotency:purge');
        self::assertSame(0, $none->getStatusCode());
        self::assertStringContainsString('0 idempotency record(s) deleted.', $none->getDisplay());
    }

    #[Test]
    public function aDeniedActionExitsWithFour(): void
    {
        $this->trip();
        $this->listener()->deny = ['SPLIT_LEDGER_MANAGE'];
        $denied                 = $this->command('nowo:split-kit:verify', ['ledgerRef' => 'trip']);
        self::assertSame(4, $denied->getStatusCode());
        self::assertStringContainsString('[ACCESS_002] Access denied.', $denied->getErrorOutput());
    }

    private function trip(): void
    {
        $this->boot();
        $ops = $this->service(SplitOperations::class, SplitOperations::class);
        $ref = new LedgerRef('trip');
        $ops->ensureLedger($ref, new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));
        foreach (['alice', 'bob'] as $member) {
            $ops->ensureMember($ref, new MemberRef($member), null, Harness::as('host'));
        }
        $ops->createExpense($ref, Harness::equal('alice', 300, 'alice', 'bob'), null, Harness::as('alice'));
    }
}

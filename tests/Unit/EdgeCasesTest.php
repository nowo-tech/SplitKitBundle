<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Unit;

use DateTimeImmutable;
use Nowo\SplitKitBundle\Application\Input\ExpenseInput;
use Nowo\SplitKitBundle\Application\Internal\LedgerUnit;
use Nowo\SplitKitBundle\Domain\Access\SplitSubject;
use Nowo\SplitKitBundle\Domain\Config\SplitKitSettings;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Exception\LedgerInvariantBrokenException;
use Nowo\SplitKitBundle\Domain\Ledger\ExpenseRevision;
use Nowo\SplitKitBundle\Domain\Ledger\Ledger;
use Nowo\SplitKitBundle\Domain\Ledger\Member;
use Nowo\SplitKitBundle\Domain\Ledger\Settlement;
use Nowo\SplitKitBundle\Domain\Ledger\ShareLine;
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
use Nowo\SplitKitBundle\Domain\Model\SettlementId;
use Nowo\SplitKitBundle\Domain\Model\SplitAction;
use Nowo\SplitKitBundle\Domain\Model\SplitMode;
use Nowo\SplitKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Command\CommandSupport;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Command\IdempotencyPurgeCommand;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Command\LedgerPurgeCommand;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Command\MemberEraseCommand;
use Nowo\SplitKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler\BridgePass;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Event\SplitAccessCheckEvent;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\ConfigurableSplitKitAccessChecker;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\SplitKitVoter;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Security\SplitPermissionSubject;
use Nowo\SplitKitBundle\NowoSplitKitBundle;
use Nowo\SplitKitBundle\Testing\Support\GrantAllGate;
use Nowo\SplitKitBundle\Tests\Fixtures\FailingWriteRunner;
use Nowo\SplitKitBundle\Tests\Fixtures\Harness;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

use function assert;
use function dirname;

final class EdgeCasesTest extends TestCase
{
    private const ID = '00000000-0000-7000-8000-000000000001';

    private const OTHER = '00000000-0000-7000-8000-000000000002';

    #[Test]
    public function factsRefuseInconsistentValues(): void
    {
        $at    = new DateTimeImmutable('2026-12-01');
        $alice = new MemberId(self::ID);
        $line  = new ShareLine($alice, 1, 100);
        $rev   = new ExpenseRevision(new ExpenseId(self::ID), Revision::first(), new MemberId(self::OTHER), 100, SplitMode::Equal, [$line], null, null, null, new ActorRef('a'), $at);
        self::assertTrue($rev->involves(new MemberId(self::OTHER)));
        self::assertTrue($rev->involves($alice));
        self::assertFalse(ExpenseRevision::isDate('01/12/2026'));
        self::assertFalse(ExpenseRevision::isDate('2026-02-30'));
        foreach ([
            static fn (): ExpenseRevision => new ExpenseRevision(new ExpenseId(self::ID), Revision::first(), $alice, 99, SplitMode::Equal, [$line], null, null, null, new ActorRef('a'), $at),
            static fn (): ExpenseRevision => new ExpenseRevision(new ExpenseId(self::ID), Revision::first(), $alice, 100, SplitMode::Equal, [$line], null, '2026-13-01', null, new ActorRef('a'), $at),
            static fn (): ExpenseRevision => new ExpenseRevision(new ExpenseId(self::ID), Revision::first(), $alice, 100, SplitMode::Equal, [$line], null, null, ' x', new ActorRef('a'), $at),
            static fn (): Settlement => new Settlement(new SettlementId(self::ID), new LedgerId(self::ID), $alice, $alice, 5, null, new ActorRef('a'), $at, 1),
            static fn (): ShareLine => new ShareLine($alice, -1, 0),
            static fn (): ExpenseInput => new ExpenseInput(new MemberRef('a'), 1, SplitMode::Equal, [], null, '2026-1-1'),
            static fn (): ExpenseInput => new ExpenseInput(new MemberRef('a'), 1, SplitMode::Equal, [], null, null, ''),
        ] as $call) {
            try {
                $call();
                self::fail('Inconsistent fact accepted.');
            } catch (InvalidValueException) {
            }
        }
    }

    #[Test]
    public function aUnitNeverCommitsBalancesThatDoNotAddUp(): void
    {
        $at     = new DateTimeImmutable('2026-12-01');
        $ledger = new Ledger(new LedgerId(self::ID), new LedgerRef('t'), new CurrencyCode('EUR'), new MinorUnits(2), LedgerStatus::Open, Revision::first(), $at, $at);
        $unit   = new LedgerUnit($ledger, [new Member(new MemberId(self::OTHER), $ledger->id, new MemberRef('a'), null, MemberStatus::Active, 5, $at)]);
        $unit->touch();
        $this->expectException(LedgerInvariantBrokenException::class);
        $unit->finish((new Harness())->store, $at);
    }

    #[Test]
    public function theAccessEventAndTheCheckerEdges(): void
    {
        $event = new SplitAccessCheckEvent(SplitAction::View, new LedgerRef('t'), new SplitSubject(), Channel::Http, new ActorRef('a'), null, false);
        $event->grant();
        self::assertTrue($event->isGranted());
        self::assertFalse($event->isDenied());
        $event->deny();
        self::assertTrue($event->isDenied());
        self::assertFalse($event->isGranted());

        $checker = new ConfigurableSplitKitAccessChecker();
        self::assertTrue($checker->canUseArea(new InMemoryUser('a', null), new LedgerRef('t')));
        self::assertFalse($checker->canUseArea(null, new LedgerRef('t')));
        self::assertFalse($checker->can(new InMemoryUser('a', null, ['ROLE_ADMIN']), SplitAction::ManageLedger, new LedgerRef('t'), new SplitSubject()));

        $voter = new SplitKitVoter(new GrantAllGate());
        $token = new UsernamePasswordToken(new InMemoryUser('a', null), 'main');
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, new SplitPermissionSubject(new LedgerRef('t')), ['SPLIT_VIEW']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $voter->vote($token, new SplitPermissionSubject(new LedgerRef('t')), ['ROLE_X']));
    }

    #[Test]
    public function theBundleToleratesAMissingDoctrineAndBridgeDefinitions(): void
    {
        $builder = new ContainerBuilder();
        (new BridgePass())->process($builder);
        $bundle     = new NowoSplitKitBundle();
        $instanceof = [];
        $bundle->prependExtension(new ContainerConfigurator($builder, new PhpFileLoader($builder, new FileLocator()), $instanceof, __FILE__, __FILE__), $builder);
        self::assertSame([], $builder->getExtensionConfig('doctrine'));
        self::assertSame(dirname(__DIR__, 2) . '/src', $bundle->getPath());
    }

    #[Test]
    public function resumableCommandsReportAPartialRun(): void
    {
        $h = new Harness(new SplitKitSettings(idempotencyTtlSeconds: SplitKitSettings::MIN_IDEMPOTENCY_TTL), wrapWriter: static fn (WriteRunnerInterface $inner): FailingWriteRunner => new FailingWriteRunner($inner));
        foreach (['a1', 'a2'] as $name) {
            $ref = new LedgerRef($name);
            $h->ops->ensureLedger($ref, new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));
            $h->ops->ensureMember($ref, new MemberRef('bob'), null, Harness::as('host'));
            $h->ops->ensureMember($ref, new MemberRef('amy'), null, Harness::as('host'));
            $h->expense($ref, 'bob', 10, 'bob', 'amy');
        }
        assert($h->writer instanceof FailingWriteRunner);
        $support = new CommandSupport();

        $h->writer->failOn = [10];
        $erase             = new CommandTester(new MemberEraseCommand($h->ops, $support));
        self::assertSame(6, $erase->execute(['memberRef' => 'bob', '--yes' => true, '--actor' => 'ops'], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('[CONFLICT_002]', $erase->getErrorOutput());

        $h->writer->failOn = [13];
        $purge             = new CommandTester(new LedgerPurgeCommand($h->ops, $support));
        self::assertSame(6, $purge->execute(['ledgerRef' => 'a2', '--yes' => true, '--actor' => 'ops'], ['capture_stderr_separately' => true]));

        $h->writer->failOn = [14];
        $ttl               = new CommandTester(new IdempotencyPurgeCommand($h->maintenance, $support));
        self::assertSame(5, $ttl->execute([], ['capture_stderr_separately' => true]));
    }
}

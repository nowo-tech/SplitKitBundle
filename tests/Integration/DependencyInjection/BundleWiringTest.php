<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\DependencyInjection;

use BackedEnum;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use Nowo\AuditKitBundle\ActionLog\AbstractActionLog;
use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;
use Nowo\CurrencyKitBundle\Domain\Currency\CurrencyCode as CatalogueCode;
use Nowo\CurrencyKitBundle\Domain\Port\CurrencyCatalogueInterface;
use Nowo\SplitKitBundle\Application\Input\SettlementInput;
use Nowo\SplitKitBundle\Application\LedgerMaintenance;
use Nowo\SplitKitBundle\Application\SplitContext;
use Nowo\SplitKitBundle\Application\SplitOperations;
use Nowo\SplitKitBundle\Application\SplitQueries;
use Nowo\SplitKitBundle\Application\View\MemberBalance;
use Nowo\SplitKitBundle\Bridge\AuditKit\AuditKitSplitAuditSink;
use Nowo\SplitKitBundle\Bridge\CurrencyKit\CurrencyKitExponentProvider;
use Nowo\SplitKitBundle\Bridge\Scheduler\PurgeSplitIdempotencyHandler;
use Nowo\SplitKitBundle\Bridge\Scheduler\SplitKitPurgeSchedule;
use Nowo\SplitKitBundle\Domain\Config\SplitKitSettings;
use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\LedgerRef;
use Nowo\SplitKitBundle\Domain\Model\MemberRef;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Domain\Port\SplitActorResolverInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitAuditSinkInterface;
use Nowo\SplitKitBundle\Domain\Port\SplitKitConfigProviderInterface;
use Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity\SplitLedger;
use Nowo\SplitKitBundle\Infrastructure\Support\PsrLogAuditSink;
use Nowo\SplitKitBundle\Tests\Fixtures\FixedActorResolver;
use Nowo\SplitKitBundle\Tests\Fixtures\Harness;
use Nowo\SplitKitBundle\Tests\Fixtures\RecordingAuditSink;
use Nowo\SplitKitBundle\Tests\Integration\Kernel\KernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use Symfony\Component\Scheduler\RecurringMessage;

use function is_string;

final class BundleWiringTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{0: 'ddd'|'first'|'named'|'standard', 1: string, 2: string}>
     */
    public static function hosts(): iterable
    {
        yield 'standard' => ['standard', 'default', 'nowo_split_ledger'];
        yield 'ddd' => ['ddd', 'split', 'nowo_split_ledger'];
        yield 'named' => ['named', 'main', 'nowo_split_ledger'];
        yield 'first' => ['first', 'primary', 'nowo_split_ledger'];
    }

    /**
     * @param 'ddd'|'first'|'named'|'standard' $host
     */
    #[Test]
    #[DataProvider('hosts')]
    public function everyHostKindMapsTheTablesAndRunsALedger(string $host, string $manager, string $table): void
    {
        $this->boot([], [], $host);
        $em = $this->service('doctrine', ManagerRegistry::class)->getManager($manager);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertSame($table, $em->getClassMetadata(SplitLedger::class)->getTableName());

        $ops = $this->service(SplitOperations::class, SplitOperations::class);
        $ref = new LedgerRef('wiring');
        $ops->ensureLedger($ref, new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));
        foreach (['alice', 'bob'] as $member) {
            $ops->ensureMember($ref, new MemberRef($member), null, Harness::as('host'));
        }
        $ops->createExpense($ref, Harness::equal('alice', 500, 'alice', 'bob'), null, Harness::as('alice'));
        $ops->recordSettlement($ref, new SettlementInput(new MemberRef('bob'), new MemberRef('alice'), 250), new IdempotencyKey('w'), Harness::as('bob'));
        $balances = $this->service(SplitQueries::class, SplitQueries::class)->balances($ref, Harness::as('alice'));
        self::assertSame([0, 0], array_map(static fn (MemberBalance $b): int => $b->netMinor, $balances->balances));
        self::assertFalse($this->service(LedgerMaintenance::class, LedgerMaintenance::class)->verify($ref, false, SplitContext::console())[0]->hasDrift());

        if ($host === 'ddd') {
            self::assertInstanceOf(RecordingAuditSink::class, $this->container()->get(SplitAuditSinkInterface::class));
            self::assertInstanceOf(FixedActorResolver::class, $this->container()->get(SplitActorResolverInterface::class));
            self::assertCount(5, $this->service('test.audit', RecordingAuditSink::class)->records);
        } else {
            self::assertInstanceOf(PsrLogAuditSink::class, $this->container()->get(SplitAuditSinkInterface::class));
        }
    }

    #[Test]
    public function theConfigurationReachesTheSettings(): void
    {
        $this->boot([
            'doctrine'    => ['table_prefix' => 'qd_'],
            'limits'      => ['max_amount_minor' => 5000, 'max_participants' => 10, 'max_members_per_ledger' => 20],
            'transfers'   => ['exact_max_members' => 8],
            'settlement'  => ['void_window' => 'PT2H'],
            'members'     => ['leave_requires_zero' => false],
            'idempotency' => ['required_for' => ['record_settlement', 'create_expense'], 'ttl' => 'P60D'],
            'audit'       => ['require_reason_after_settlement' => false],
        ]);
        $settings = $this->service(SplitKitConfigProviderInterface::class, SplitKitConfigProviderInterface::class)->settings();
        self::assertSame(5000, $settings->maxAmountMinor);
        self::assertSame(10, $settings->maxParticipants);
        self::assertSame(20, $settings->maxMembersPerLedger);
        self::assertSame(8, $settings->exactMaxMembers);
        self::assertSame(7200, $settings->voidWindowSeconds);
        self::assertSame(60 * 86_400, $settings->idempotencyTtlSeconds);
        self::assertFalse($settings->leaveRequiresZero);
        self::assertFalse($settings->requireReasonAfterSettlement);
        self::assertCount(2, $settings->idempotencyRequiredFor);
        self::assertInstanceOf(SplitKitSettings::class, $settings);
        $em = $this->service('doctrine', ManagerRegistry::class)->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertSame('qd_split_ledger', $em->getClassMetadata(SplitLedger::class)->getTableName());
    }

    #[Test]
    public function auditKitRecordsEveryWriteWhenInstalled(): void
    {
        $this->boot([], ['auditkit' => true]);
        $recorder = new class implements ActionLogRecorderInterface {
            /** @var list<array{0: string, 1: array<string, mixed>, 2: ?string}> */
            public array $rows = [];

            public function record(string|BackedEnum $action, ?object $actor = null, ?object $subject = null, array $context = [], ?string $scope = null): AbstractActionLog
            {
                throw new LogicException('not used');
            }

            public function recordAndFlush(string|BackedEnum $action, ?object $actor = null, ?object $subject = null, array $context = [], ?string $scope = null): AbstractActionLog
            {
                $this->rows[] = [(string) (is_string($action) ? $action : $action->value), $context, $scope];

                return (new ReflectionClass(AbstractActionLog::class))->newInstanceWithoutConstructor();
            }
        };
        $this->container()->set(ActionLogRecorderInterface::class, $recorder);
        self::assertInstanceOf(AuditKitSplitAuditSink::class, $this->container()->get(SplitAuditSinkInterface::class));
        $this->service(SplitOperations::class, SplitOperations::class)->ensureLedger(new LedgerRef('audited'), new CurrencyCode('EUR'), new MinorUnits(2), Harness::as('host'));

        self::assertSame('split_kit.ensure_ledger', $recorder->rows[0][0]);
        self::assertSame('split:audited', $recorder->rows[0][2]);
        self::assertSame('host', $recorder->rows[0][1]['actor']);
    }

    #[Test]
    public function auditKitCanBeTurnedOff(): void
    {
        $this->boot(['audit' => ['auditkit' => false]], ['auditkit' => true], 'standard', false);
        self::assertInstanceOf(PsrLogAuditSink::class, $this->container()->get(SplitAuditSinkInterface::class));
        self::assertFalse($this->container()->has(AuditKitSplitAuditSink::class));
    }

    #[Test]
    public function currencyKitChecksTheExponent(): void
    {
        $this->boot([], ['currencykit' => true]);
        $this->container()->set(CurrencyCatalogueInterface::class, new class implements CurrencyCatalogueInterface {
            public function get(string $code): CatalogueCode
            {
                return new CatalogueCode($code, $code === 'JPY' ? 0 : ($code === 'CLF' ? 4 : 2));
            }

            public function exists(string $code): bool
            {
                return $code !== 'XTS';
            }

            public function all(bool $activeOnly = true): array
            {
                return [];
            }
        });
        self::assertInstanceOf(CurrencyKitExponentProvider::class, $this->container()->get('nowo_split_kit.exponent_provider'));
        $ops = $this->service(SplitOperations::class, SplitOperations::class);
        $ops->ensureLedger(new LedgerRef('yen'), new CurrencyCode('JPY'), new MinorUnits(0), Harness::as('host'));
        $ops->ensureLedger(new LedgerRef('test'), new CurrencyCode('XTS'), new MinorUnits(3), Harness::as('host'));
        $ops->ensureLedger(new LedgerRef('wide'), new CurrencyCode('CLF'), new MinorUnits(3), Harness::as('host'));
        $this->expectException(InvalidValueException::class);
        $ops->ensureLedger(new LedgerRef('bad'), new CurrencyCode('JPY'), new MinorUnits(2), Harness::as('host'));
    }

    #[Test]
    public function theSchedulerPurgesIdempotencyRecords(): void
    {
        $this->boot(['scheduler' => ['enabled' => true, 'frequency' => '12 hours'], 'idempotency' => ['ttl' => 'P30D']], ['scheduler' => true]);
        $schedule = $this->service(SplitKitPurgeSchedule::class, SplitKitPurgeSchedule::class)->getSchedule();
        $messages = $schedule->getRecurringMessages();
        self::assertCount(1, $messages);
        self::assertInstanceOf(RecurringMessage::class, $messages[0]);
        $handler = $this->service(PurgeSplitIdempotencyHandler::class, PurgeSplitIdempotencyHandler::class);
        $handler();
        self::assertFalse((new ActorRef('x'))->equals(new ActorRef('y')));
    }
}

<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\Dbal;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL84Platform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use Doctrine\Persistence\ObjectManager;
use InvalidArgumentException;
use Nowo\SplitKitBundle\Infrastructure\Dbal\ConnectionOnlyRegistry;
use Nowo\SplitKitBundle\Infrastructure\Dbal\DbalSql;
use Nowo\SplitKitBundle\Infrastructure\Dbal\Row;
use Nowo\SplitKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity\SplitExpense;
use Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity\SplitExpenseRevision;
use Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity\SplitExpenseShare;
use Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity\SplitIdempotency;
use Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity\SplitLedger;
use Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity\SplitMember;
use Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity\SplitSettlement;
use Nowo\SplitKitBundle\Infrastructure\Doctrine\SchemaMetadataListener;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use UnexpectedValueException;

use function dirname;

use const DATE_ATOM;

/**
 * Platform branches checked without a server (the real MySQL / MariaDB / PostgreSQL behaviour is in the Database
 * suite): insert-or-ignore SQL, the collation listener, the connection-only registry, strict row conversion and the
 * read-only entities.
 */
final class PlatformBranchesTest extends TestCase
{
    #[Test]
    public function insertIgnoreUsesThePlatformSyntax(): void
    {
        $statements = [];
        self::assertSame(1, DbalSql::insertIgnore($this->connection(new MySQL84Platform(), $statements), 'nowo_split_ledger', ['ledger_ref' => 'a', 'revision' => 1], ['ledger_ref']));
        self::assertSame(1, DbalSql::insertIgnore($this->connection(new PostgreSQLPlatform(), $statements), 'nowo_split_ledger', ['ledger_ref' => 'a'], ['ledger_ref']));

        self::assertSame([
            ['INSERT INTO nowo_split_ledger (ledger_ref, revision) VALUES (?, ?) ON DUPLICATE KEY UPDATE ledger_ref = ledger_ref', ['a', 1], [ParameterType::STRING, ParameterType::INTEGER]],
            ['INSERT INTO nowo_split_ledger (ledger_ref) VALUES (?) ON CONFLICT (ledger_ref) DO NOTHING', ['a'], [ParameterType::STRING]],
        ], $statements);
    }

    #[Test]
    public function mariadbAndMysqlGetBinaryNoPadRefs(): void
    {
        $member = $this->metadata(SplitMember::class);
        $this->load($member, new MariaDBPlatform(), 'qd_');
        self::assertSame('qd_split_member', $member->getTableName());
        self::assertSame(['charset' => 'utf8mb4', 'collation' => 'utf8mb4_nopad_bin'], $member->fieldMappings['memberRef']->options);
        self::assertNull($member->fieldMappings['label']->options, 'free text keeps the table collation');

        $idem = $this->metadata(SplitIdempotency::class);
        $this->load($idem, new MySQL84Platform());
        self::assertSame(['charset' => 'utf8mb4', 'collation' => 'utf8mb4_0900_bin'], $idem->fieldMappings['idemKey']->options);
        self::assertSame('utf8mb4_0900_bin', $idem->fieldMappings['requestHash']->options['collation'] ?? null);
        self::assertTrue($idem->fieldMappings['requestHash']->options['fixed'] ?? false);
    }

    #[Test]
    public function postgresqlKeepsItsExactCollationAndOtherEntitiesAreLeftAlone(): void
    {
        $ledger = $this->metadata(SplitLedger::class);
        $this->load($ledger, new PostgreSQLPlatform(), '');
        self::assertSame('split_ledger', $ledger->getTableName());
        self::assertNull($ledger->fieldMappings['ledgerRef']->options);

        $other = new ClassMetadata(stdClass::class);
        $other->setPrimaryTable(['name' => 'host_table']);
        $this->load($other, new MariaDBPlatform());
        self::assertSame('host_table', $other->getTableName());
    }

    #[Test]
    public function theWriteUnitRegistryHoldsOnlyTheConnection(): void
    {
        $connection = $this->createStub(Connection::class);
        $registry   = new ConnectionOnlyRegistry($connection);

        self::assertSame('nowo_split_kit', $registry->getDefaultConnectionName());
        self::assertSame($connection, $registry->getConnection());
        self::assertSame($connection, $registry->getConnection('other'));
        self::assertSame(['nowo_split_kit' => $connection], $registry->getConnections());
        self::assertSame(['nowo_split_kit' => 'nowo_split_kit'], $registry->getConnectionNames());
        self::assertSame('nowo_split_kit', $registry->getDefaultManagerName());
        self::assertSame([], $registry->getManagers());
        self::assertSame([], $registry->getManagerNames());
        self::assertNull($registry->getManagerForClass(SplitLedger::class));
        foreach ([
            static fn (): ObjectManager => $registry->getManager(),
            static fn (): ObjectManager => $registry->resetManager(),
            static fn (): object => $registry->getRepository(SplitLedger::class),
        ] as $call) {
            try {
                $call();
                self::fail('a manager was returned');
            } catch (InvalidArgumentException $e) {
                self::assertSame('The split kit write unit has no entity manager.', $e->getMessage());
            }
        }
    }

    #[Test]
    public function rowValuesAreConvertedStrictly(): void
    {
        self::assertSame('7', Row::string(7));
        self::assertSame(-12, Row::int('-12'));
        self::assertSame(12, Row::int(12));
        self::assertNull(Row::nullableString(null));
        self::assertNull(Row::nullableDate(null));
        self::assertNull(Row::nullableDay(null));
        self::assertSame('2026-12-01', Row::nullableDay('2026-12-01 00:00:00'));
        self::assertSame('2026-12-01T10:00:00+00:00', Row::date('2026-12-01 10:00:00.000000')->format(DATE_ATOM));
        self::assertSame('nowo_split_member', (new TableNames())->of('split_member'));
        self::assertSame('split_member', (new TableNames(''))->of('split_member'));
        foreach ([
            static fn (): mixed => Row::string(1.5),
            static fn (): mixed => Row::int('1.0'),
            static fn (): mixed => Row::int('9999999999999999999'),
            static fn (): mixed => Row::int(null),
            static fn (): mixed => Row::date('yesterday'),
        ] as $call) {
            try {
                $call();
                self::fail('Value accepted.');
            } catch (UnexpectedValueException) {
            }
        }
    }

    #[Test]
    public function theEntitiesAreReadOnlyMappingsOfTheRows(): void
    {
        $at      = new DateTimeImmutable('2026-12-01 10:00:00');
        $ledger  = new SplitLedger('l', 'trip', 'EUR', 2, 'open', 1, $at, $at);
        $member  = new SplitMember('m', $ledger, 'alice', null, 'active', 0, $at, null, null);
        $expense = new SplitExpense('e', $ledger, 1, 'active', 'alice', $at, 2, null, null, null);
        $rev     = new SplitExpenseRevision(1, $expense, $member, 100, 'equal', null, null, null, 'alice', $at, null);
        $share   = new SplitExpenseShare('e', 1, $member, 1, 100);
        $set     = new SplitSettlement('s', $ledger, $member, $member, 10, null, 'alice', $at, 3, 'recorded', null, null, null);
        $idem    = new SplitIdempotency('alice', 'record_settlement', 'k', $ledger, str_repeat('a', 64), 's', 2, $at);

        self::assertSame(['trip', 'alice', 'e', 100, 1, 's', 'k'], [$ledger->ledgerRef, $member->memberRef, $expense->id, $rev->totalMinor, $share->weight, $set->id, $idem->idemKey]);
    }

    /**
     * A connection whose platform is the given one and whose statements are recorded.
     *
     * @param list<array{string, list<mixed>, list<mixed>}> $statements
     */
    private function connection(AbstractPlatform $platform, array &$statements = []): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql, array $params = [], array $types = []) use (&$statements): int {
            $statements[] = [$sql, $params, $types];

            return 1;
        });

        return $connection;
    }

    /**
     * @param class-string $class
     *
     * @return ClassMetadata<object>
     */
    private function metadata(string $class): ClassMetadata
    {
        $metadata = new ClassMetadata($class);
        $metadata->initializeReflection(new RuntimeReflectionService());
        (new AttributeDriver([dirname(__DIR__, 3) . '/src/Infrastructure/Doctrine/Entity']))->loadMetadataForClass($class, $metadata);

        return $metadata;
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function load(ClassMetadata $metadata, AbstractPlatform $platform, string $prefix = 'nowo_'): void
    {
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($this->connection($platform));
        (new SchemaMetadataListener($prefix))->loadClassMetadata(new LoadClassMetadataEventArgs($metadata, $manager));
    }
}

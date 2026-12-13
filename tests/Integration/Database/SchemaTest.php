<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\Database;

use Doctrine\ORM\Tools\SchemaTool;
use Nowo\SplitKitBundle\Tests\Support\TestDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Both host kinds (contract section 18): the attribute mapping (standard host) and the XML mapping (DDD host) give the
 * same schema on every platform (compared with the DBAL comparator: column order is not part of a table), and the refs
 * get binary NO PAD collations on MySQL / MariaDB (REQ-SEC-006).
 */
final class SchemaTest extends TestCase
{
    #[Test]
    public function attributeAndXmlMappingsGiveTheSameSchema(): void
    {
        $connection = TestDatabase::connection();
        try {
            $schemas = [];
            $sql     = [];
            foreach (['attribute', 'xml'] as $mapping) {
                $manager           = TestDatabase::entityManager($connection, $mapping);
                $classes           = $manager->getMetadataFactory()->getAllMetadata();
                $schemas[$mapping] = (new SchemaTool($manager))->getSchemaFromMetadata($classes);
                $sql[$mapping]     = (new SchemaTool($manager))->getCreateSchemaSql($classes);
            }
            self::assertTrue($connection->createSchemaManager()->createComparator()->compareSchemas($schemas['attribute'], $schemas['xml'])->isEmpty());
            self::assertCount(7, array_filter($sql['xml'], static fn (string $s): bool => str_starts_with($s, 'CREATE TABLE nowo_split_')));

            $family = TestDatabase::family($connection);
            if ($family === 'mysql' || $family === 'mariadb') {
                $ledger = array_values(array_filter($sql['xml'], static fn (string $s): bool => str_starts_with($s, 'CREATE TABLE nowo_split_ledger ')));
                self::assertCount(1, $ledger);
                self::assertStringContainsString('ledger_ref VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL COLLATE `' . ($family === 'mariadb' ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin') . '`', $ledger[0]);
            }
        } finally {
            $connection->close();
        }
    }
}

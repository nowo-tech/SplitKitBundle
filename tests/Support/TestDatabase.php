<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Support;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\Driver\AttributeDriver;
use Doctrine\ORM\Mapping\Driver\SimplifiedXmlDriver;
use Doctrine\ORM\Tools\SchemaTool;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitMiddleware;
use Nowo\SplitKitBundle\Infrastructure\Dbal\AfterCommit\AfterCommitQueue;
use Nowo\SplitKitBundle\Infrastructure\Doctrine\SchemaMetadataListener;

use function dirname;
use function is_string;

use const PHP_VERSION_ID;

/**
 * The test database: `NOWO_TEST_DATABASE_URL` (CI matrix: MySQL 8.4 / 9.x, MariaDB 11.4, PostgreSQL 17) or a SQLite
 * file. Builds connections, an entity manager with the bundle's mapping (XML or attributes) and the schema listener.
 */
final class TestDatabase
{
    /** Entity namespace. */
    public const ENTITIES = 'Nowo\SplitKitBundle\Infrastructure\Doctrine\Entity';

    /**
     * The database URL.
     */
    public static function url(): string
    {
        $url = getenv('NOWO_TEST_DATABASE_URL');
        if (is_string($url) && $url !== '') {
            return $url;
        }
        $dir = sys_get_temp_dir() . '/nowo-split-kit-tests';
        if (!is_dir($dir)) {
            mkdir($dir, 0o777, true);
        }

        return 'sqlite:///' . $dir . '/test.sqlite';
    }

    /**
     * Whether the database is a real server (not SQLite).
     */
    public static function isServer(): bool
    {
        $url = getenv('NOWO_TEST_DATABASE_URL');

        return is_string($url) && $url !== '';
    }

    /**
     * A new connection; with `$afterCommit`, through the bundle's after-commit middleware (as DoctrineBundle wires it),
     * around an optional `$inner` middleware.
     */
    public static function connection(?AfterCommitQueue $afterCommit = null, ?Middleware $inner = null): Connection
    {
        $params      = (new DsnParser(['mysql' => 'pdo_mysql', 'pgsql' => 'pdo_pgsql', 'sqlite' => 'pdo_sqlite']))->parse(self::url());
        $config      = new DbalConfiguration();
        $middlewares = $inner instanceof Middleware ? [$inner] : [];
        if ($afterCommit instanceof AfterCommitQueue) {
            $middlewares[] = new AfterCommitMiddleware($afterCommit);
        }
        $config->setMiddlewares($middlewares);

        return DriverManager::getConnection($params, $config);
    }

    /**
     * An entity manager on the connection with the bundle's mapping.
     */
    public static function entityManager(Connection $connection, string $mapping = 'xml', string $prefix = 'nowo_'): EntityManager
    {
        $config = new Configuration();
        $config->setMetadataDriverImpl($mapping === 'xml'
            ? new SimplifiedXmlDriver([dirname(__DIR__, 2) . '/src/Resources/config/doctrine' => self::ENTITIES])
            : new AttributeDriver([dirname(__DIR__, 2) . '/src/Infrastructure/Doctrine/Entity']));
        $config->setProxyDir(sys_get_temp_dir() . '/nowo-split-kit-proxies');
        $config->setProxyNamespace('NowoSplitKitProxies');
        $config->setAutoGenerateProxyClasses(true);
        if (PHP_VERSION_ID >= 80400) {
            $config->enableNativeLazyObjects(true);
        }
        $events = new EventManager();
        $events->addEventListener([Events::loadClassMetadata], new SchemaMetadataListener($prefix));

        return new EntityManager($connection, $config, $events);
    }

    /**
     * Drops and creates the bundle's tables of the entity manager.
     */
    public static function reset(EntityManager $entityManager): void
    {
        $tool    = new SchemaTool($entityManager);
        $classes = $entityManager->getMetadataFactory()->getAllMetadata();
        $tool->dropSchema($classes);
        $tool->createSchema($classes);
    }

    /**
     * A fresh database: connection and empty bundle tables.
     *
     * @return array{0: Connection, 1: EntityManager}
     */
    public static function fresh(string $mapping = 'xml', string $prefix = 'nowo_', ?AfterCommitQueue $afterCommit = null): array
    {
        $connection = self::connection($afterCommit);
        $manager    = self::entityManager($connection, $mapping, $prefix);
        self::reset($manager);

        return [$connection, $manager];
    }

    /**
     * The platform family: `mysql`, `mariadb`, `postgresql` or `sqlite`.
     */
    public static function family(Connection $connection): string
    {
        $platform = $connection->getDatabasePlatform();

        return match (true) {
            $platform instanceof MariaDBPlatform       => 'mariadb',
            $platform instanceof AbstractMySQLPlatform => 'mysql',
            $platform instanceof PostgreSQLPlatform    => 'postgresql',
            default                                    => 'sqlite',
        };
    }

    /**
     * Makes a connection give up a lock wait after about one second.
     */
    public static function shortLockWait(Connection $connection): void
    {
        $connection->executeStatement(self::family($connection) === 'postgresql' ? "SET lock_timeout = '1000ms'" : 'SET SESSION innodb_lock_wait_timeout = 1');
    }
}

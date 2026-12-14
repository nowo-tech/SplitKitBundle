<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\Kernel;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\SplitKitBundle\Tests\Fixtures\AccessListener;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Boots {@see TestKernel} with a configuration, creates the bundle's tables on the configured entity manager and runs
 * commands. The compiled containers of a previous run are removed once per class, so the extension, the configuration
 * tree and the compiler pass really run (coverage).
 */
abstract class KernelTestCase extends TestCase
{
    protected ?TestKernel $kernel = null;

    public static function setUpBeforeClass(): void
    {
        (new Filesystem())->remove(sys_get_temp_dir() . '/nowo-split-kit-kernel');
    }

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, bool> $features
     * @param 'ddd'|'first'|'named'|'standard' $host
     */
    protected function boot(array $config = [], array $features = [], string $host = 'standard', bool $schema = true): ContainerInterface
    {
        $this->kernel?->shutdown();
        $this->kernel = new TestKernel($config, $features, $host);
        $this->kernel->boot();
        if ($schema) {
            $registry = $this->service('doctrine', ManagerRegistry::class);
            $manager  = $registry->getManager(match ($host) {
                'ddd'   => 'split',
                'named' => 'main',
                'first' => 'primary',
                default => 'default',
            });
            self::assertInstanceOf(EntityManagerInterface::class, $manager);
            $tool    = new SchemaTool($manager);
            $classes = $manager->getMetadataFactory()->getAllMetadata();
            $tool->dropSchema($classes);
            $tool->createSchema($classes);
        }

        return $this->container();
    }

    /**
     * The test container of the booted kernel.
     *
     * @phpstan-impure
     */
    protected function container(): ContainerInterface
    {
        self::assertNotNull($this->kernel);
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }

    /**
     * A service of the expected class.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function service(string $id, string $class): object
    {
        $service = $this->container()->get($id);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    /**
     * The bundle's connection.
     */
    protected function connection(): Connection
    {
        return $this->service('nowo_split_kit.connection', Connection::class);
    }

    protected function listener(): AccessListener
    {
        return $this->service('test.access_listener', AccessListener::class);
    }

    /**
     * Runs a command; returns the tester.
     *
     * @param array<string, mixed> $input
     */
    protected function command(string $name, array $input = []): CommandTester
    {
        self::assertNotNull($this->kernel);
        $application = new Application($this->kernel);
        $tester      = new CommandTester($application->find($name));
        $tester->execute($input, ['capture_stderr_separately' => true]);

        return $tester;
    }
}

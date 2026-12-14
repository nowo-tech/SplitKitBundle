<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\Kernel;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface;
use Nowo\CurrencyKitBundle\Domain\Port\CurrencyCatalogueInterface;
use Nowo\SplitKitBundle\Infrastructure\Symfony\Event\SplitKitEvents;
use Nowo\SplitKitBundle\NowoSplitKitBundle;
use Nowo\SplitKitBundle\Tests\Fixtures\AccessListener;
use Nowo\SplitKitBundle\Tests\Fixtures\FixedActorResolver;
use Nowo\SplitKitBundle\Tests\Fixtures\RecordingAuditSink;
use Nowo\SplitKitBundle\Tests\Fixtures\RecordingLogger;
use Nowo\SplitKitBundle\Tests\Support\TestDatabase;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

use function dirname;

/**
 * Kernel of the integration tests: FrameworkBundle, DoctrineBundle and the bundle; SecurityBundle (in-memory users,
 * role hierarchy) on request; AuditKit and CurrencyKit collaborators as synthetic services on request. The clock is a
 * MockClock (2026-12-01 10:00 UTC), the logger a {@see RecordingLogger} (a NullLogger with `quiet`).
 *
 * Host kinds (REQ-ARCH-001): `standard` = default entity manager, attribute mapping, default resolver and checker;
 * `ddd` = a second connection and entity manager `split`, XML mapping, own actor resolver and audit sink; `named` =
 * the default entity manager is `main`; `first` = no default entity manager declared, the first one (`primary`) is
 * used.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $bundleConfig `nowo_split_kit` configuration
     * @param array<string, bool> $features security, auditkit, currencykit, scheduler, quiet, no_debug
     * @param 'ddd'|'first'|'named'|'standard' $host
     */
    public function __construct(
        private readonly array $bundleConfig = [],
        private readonly array $features = [],
        private readonly string $host = 'standard',
    ) {
        parent::__construct('test', !($features['no_debug'] ?? false));
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        if ($this->feature('security')) {
            yield new SecurityBundle();
        }
        yield new NowoSplitKitBundle();
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 3);
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/nowo-split-kit-kernel/' . $this->id() . '/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/nowo-split-kit-kernel/' . $this->id() . '/log';
    }

    /**
     * The host kind.
     */
    public function host(): string
    {
        return $this->host;
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->register('test.mock_clock', MockClock::class)->setArguments(['2026-12-01 10:00:00', 'UTC'])->setPublic(true);
        $container->register('logger', $this->feature('quiet') ? NullLogger::class : RecordingLogger::class)->setPublic(true);
        $container->register('test.audit', RecordingAuditSink::class)->setPublic(true);
        $container->register('test.actor_resolver', FixedActorResolver::class)->setArguments(['resolved-actor']);
        $container->register('test.access_listener', AccessListener::class)->setPublic(true)
            ->addTag('kernel.event_listener', ['event' => SplitKitEvents::ACCESS_CHECK, 'method' => 'onAccessCheck']);
        if ($this->feature('auditkit')) {
            $container->register(ActionLogRecorderInterface::class)->setSynthetic(true)->setPublic(true);
        }
        if ($this->feature('currencykit')) {
            $container->register(CurrencyCatalogueInterface::class)->setSynthetic(true)->setPublic(true);
        }
        $container->addCompilerPass(new TestOverridesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -1000);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test'                  => true,
            'secret'                => 'split-kit-test',
            'http_method_override'  => false,
            'handle_all_throwables' => true,
            'php_errors'            => ['log' => true],
            'translator'            => ['fallbacks' => ['en']],
            'cache'                 => ['app' => 'cache.adapter.array'],
            'messenger'             => $this->feature('scheduler') ? ['transports' => ['sync' => 'sync://']] : false,
            'scheduler'             => $this->feature('scheduler') ? [] : false,
        ]);
        $url = TestDatabase::url();
        $container->extension('doctrine', match ($this->host) {
            'ddd' => [
                'dbal' => ['default_connection' => 'default', 'connections' => ['default' => ['url' => $url], 'split' => ['url' => $url]]],
                'orm'  => ['default_entity_manager' => 'default', 'entity_managers' => [
                    'default' => ['connection' => 'default'],
                    'split'   => ['connection' => 'split'],
                ]],
            ],
            'named' => ['dbal' => ['url' => $url], 'orm' => ['default_entity_manager' => 'main', 'entity_managers' => ['main' => ['connection' => 'default']]]],
            'first' => ['dbal' => ['url' => $url], 'orm' => ['entity_managers' => ['primary' => ['connection' => 'default'], 'secondary' => ['connection' => 'default']]]],
            default => ['dbal' => ['url' => $url], 'orm' => ['entity_managers' => ['default' => ['connection' => 'default']]]],
        });
        if ($this->feature('security')) {
            $container->extension('security', [
                'providers' => ['memory' => ['memory' => ['users' => [
                    'alice'   => ['password' => 'x', 'roles' => ['ROLE_USER']],
                    'manager' => ['password' => 'x', 'roles' => ['ROLE_SUPER']],
                ]]]],
                'role_hierarchy' => ['ROLE_SUPER' => ['ROLE_SPLIT_MANAGER']],
                'firewalls'      => ['main' => ['lazy' => true, 'provider' => 'memory']],
            ]);
        }
        $defaults = $this->host === 'ddd'
            ? ['doctrine' => ['connection' => 'split', 'entity_manager' => 'split', 'mapping' => 'xml'], 'actor_resolver' => 'test.actor_resolver', 'audit' => ['sink' => 'test.audit']]
            : ['doctrine' => ['mapping' => $this->host === 'standard' ? 'attribute' : 'xml']];
        $container->extension('nowo_split_kit', array_replace_recursive($defaults, $this->bundleConfig));
    }

    private function feature(string $name): bool
    {
        return $this->features[$name] ?? false;
    }

    private function id(): string
    {
        return md5(serialize([$this->bundleConfig, $this->features, $this->host, TestDatabase::url()]));
    }
}

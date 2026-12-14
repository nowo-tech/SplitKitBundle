<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\DependencyInjection;

use Nowo\SplitKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use Nowo\SplitKitBundle\Infrastructure\Symfony\DependencyInjection\Requirement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;

final class ConfigurationTreeTest extends TestCase
{
    #[Test]
    public function theDefaultsAreSafe(): void
    {
        $config = self::process([]);
        self::assertSame('default', $config['doctrine']['connection']);
        self::assertSame('nowo_', $config['doctrine']['table_prefix']);
        self::assertSame('attribute', $config['doctrine']['mapping']);
        self::assertSame(['record_settlement'], $config['idempotency']['required_for']);
        self::assertNull($config['idempotency']['ttl']);
        self::assertSame([], $config['security']['manager_roles']);
        self::assertFalse($config['security']['allow_unauthenticated']);
        self::assertSame('PT24H', $config['settlement']['void_window']);
        self::assertSame(12, $config['transfers']['exact_max_members']);
        self::assertFalse($config['ui']['enabled']);
        self::assertFalse($config['api']['enabled']);
        self::assertSame('', self::process(['doctrine' => ['table_prefix' => '']])['doctrine']['table_prefix']);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalid(): iterable
    {
        yield 'prefix' => [['doctrine' => ['table_prefix' => 'Bad-']]];
        yield 'prefix type' => [['doctrine' => ['table_prefix' => 5]]];
        yield 'mapping' => [['doctrine' => ['mapping' => 'yaml']]];
        yield 'replays' => [['transaction' => ['max_replays' => 11]]];
        yield 'amount' => [['limits' => ['max_amount_minor' => 1_000_000_000_000]]];
        yield 'exact' => [['transfers' => ['exact_max_members' => 17]]];
        yield 'window' => [['settlement' => ['void_window' => '24 hours']]];
        yield 'window months' => [['settlement' => ['void_window' => 'P1M']]];
        yield 'window empty' => [['settlement' => ['void_window' => 'P']]];
        yield 'window T' => [['settlement' => ['void_window' => 'P1DT']]];
        yield 'ttl short' => [['idempotency' => ['ttl' => 'P29D']]];
        yield 'ttl text' => [['idempotency' => ['ttl' => 'forever']]];
        yield 'operation' => [['idempotency' => ['required_for' => ['delete_everything']]]];
        yield 'ui' => [['ui' => ['enabled' => true]]];
        yield 'api' => [['api' => ['enabled' => true]]];
        yield 'unknown key' => [['actor_member_map' => []]];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[Test]
    #[DataProvider('invalid')]
    public function invalidConfigurationFailsTheBuild(array $config): void
    {
        $this->expectException(InvalidConfigurationException::class);
        self::process($config);
    }

    #[Test]
    public function durationsBecomeSeconds(): void
    {
        self::assertSame(86_400, ConfigurationTree::seconds('PT24H'));
        self::assertSame(90_061, ConfigurationTree::seconds('P1DT1H1M1S'));
        self::assertNull(ConfigurationTree::seconds(null));
        self::assertNull(ConfigurationTree::seconds('P1Y'));
    }

    #[Test]
    public function aRequirementFailsTheBuild(): void
    {
        Requirement::check(true, 'never');
        $this->expectException(InvalidArgumentException::class);
        Requirement::check(false, 'package missing');
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, array<string, mixed>>
     */
    private static function process(array $config): array
    {
        $tree = new TreeBuilder('nowo_split_kit');
        ConfigurationTree::define($tree->getRootNode());

        /** @var array<string, array<string, mixed>> $processed */
        $processed = (new Processor())->process($tree->buildTree(), [$config]);

        return $processed;
    }
}

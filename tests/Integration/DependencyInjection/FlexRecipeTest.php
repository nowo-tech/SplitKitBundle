<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Integration\DependencyInjection;

use Nowo\SplitKitBundle\Infrastructure\Symfony\DependencyInjection\ConfigurationTree;
use Nowo\SplitKitBundle\NowoSplitKitBundle;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Yaml\Yaml;

use function dirname;
use function file_get_contents;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * REQ-RECIPE-001: the Flex recipe in `.symfony/recipe/` registers the bundle, copies a configuration the strict tree
 * accepts with the documented defaults, and prints the next steps.
 */
final class FlexRecipeTest extends TestCase
{
    private const RECIPE = '/.symfony/recipe/nowo-tech/split-kit-bundle/0.1';

    #[Test]
    public function theManifestRegistersTheBundleAndCopiesTheConfiguration(): void
    {
        $manifest = json_decode((string) file_get_contents(self::dir() . '/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertIsArray($manifest['bundles'] ?? null);
        self::assertSame(['all'], $manifest['bundles'][NowoSplitKitBundle::class] ?? null);
        self::assertSame(['config/' => '%CONFIG_DIR%/'], $manifest['copy-from-recipe'] ?? null);
        self::assertStringContainsString('nowo:split-kit:verify', (string) file_get_contents(self::dir() . '/post-install.txt'));
    }

    #[Test]
    public function theCopiedConfigurationIsValidAndHoldsTheDefaults(): void
    {
        $config = Yaml::parseFile(self::dir() . '/config/packages/nowo_split_kit.yaml');
        self::assertIsArray($config);
        self::assertIsArray($config[NowoSplitKitBundle::ALIAS] ?? null);
        $processor = new Processor();
        $copied    = $processor->process(self::tree(), [$config[NowoSplitKitBundle::ALIAS]]);
        $defaults  = $processor->process(self::tree(), [[]]);

        self::assertEquals($defaults, $copied, 'The recipe file must only spell out the defaults.');
        $security = $copied['security'] ?? null;
        self::assertIsArray($security);
        self::assertSame([], $security['manager_roles']);
        self::assertFalse($security['allow_unauthenticated']);
    }

    private static function tree(): NodeInterface
    {
        $tree = new TreeBuilder(NowoSplitKitBundle::ALIAS);
        ConfigurationTree::define($tree->getRootNode());

        return $tree->buildTree();
    }

    private static function dir(): string
    {
        return dirname(__DIR__, 3) . self::RECIPE;
    }
}

<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\DependencyInjection\Compiler;

use Nowo\SplitKitBundle\Bridge\AuditKit\AuditKitSplitAuditSink;
use Nowo\SplitKitBundle\Bridge\CurrencyKit\CurrencyKitExponentProvider;
use Nowo\SplitKitBundle\Domain\Port\SplitAuditSinkInterface;
use Nowo\SplitKitBundle\Infrastructure\Symfony\DependencyInjection\ServiceDefinitions;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Switches the bridges on only when the bridged service really exists (package installed and bundle registered):
 * AuditKit's recorder becomes the audit sink (unless the host set `audit.sink` or `audit.auditkit: false`);
 * CurrencyKit's catalogue checks ledger exponents. Otherwise their definitions are removed.
 */
final class BridgePass implements CompilerPassInterface
{
    /** AuditKit's recorder service id. */
    public const AUDITKIT_RECORDER = 'Nowo\AuditKitBundle\ActionLog\ActionLogRecorderInterface';

    /** CurrencyKit's catalogue service id. */
    public const CURRENCYKIT_CATALOGUE = 'Nowo\CurrencyKitBundle\Domain\Port\CurrencyCatalogueInterface';

    /** Alias of the exponent provider (absent without CurrencyKit). */
    public const EXPONENTS = ServiceDefinitions::P . 'exponent_provider';

    /**
     * {@inheritDoc}
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(AuditKitSplitAuditSink::class)) {
            return;
        }
        if ($container->getParameter(ServiceDefinitions::P . 'auditkit') === true && $container->has(self::AUDITKIT_RECORDER)) {
            $container->getDefinition(AuditKitSplitAuditSink::class)->setAbstract(false);
            $container->setAlias(SplitAuditSinkInterface::class, AuditKitSplitAuditSink::class);
        } else {
            $container->removeDefinition(AuditKitSplitAuditSink::class);
        }
        if ($container->has(self::CURRENCYKIT_CATALOGUE)) {
            $container->getDefinition(CurrencyKitExponentProvider::class)->setAbstract(false);
            $container->setAlias(self::EXPONENTS, CurrencyKitExponentProvider::class);
        } else {
            $container->removeDefinition(CurrencyKitExponentProvider::class);
        }
    }
}

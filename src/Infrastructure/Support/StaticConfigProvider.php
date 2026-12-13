<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Support;

use Nowo\SplitKitBundle\Domain\Config\SplitKitSettings;
use Nowo\SplitKitBundle\Domain\Port\SplitKitConfigProviderInterface;

/**
 * The default settings provider: the values of the bundle configuration (REQ-RUNTIME-004 default source).
 */
final readonly class StaticConfigProvider implements SplitKitConfigProviderInterface
{
    /**
     * Wraps the settings.
     */
    public function __construct(private SplitKitSettings $settings)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function settings(): SplitKitSettings
    {
        return $this->settings;
    }
}

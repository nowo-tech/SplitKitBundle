<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Port;

use Nowo\SplitKitBundle\Domain\Config\SplitKitSettings;

/**
 * The runtime settings (REQ-RUNTIME-004), read on every operation: default from the bundle configuration; a host may
 * serve them from its database (InstanceSettings) by replacing this port. Values are clamped by the bundle.
 */
interface SplitKitConfigProviderInterface
{
    /**
     * The settings for the current operation.
     */
    public function settings(): SplitKitSettings;
}

<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Dbal;

/**
 * The bundle's table names with the configured prefix (`doctrine.table_prefix`, default `nowo_`, REQ-ORM-002). The
 * DBAL store and the Doctrine mapping listener both use it.
 */
final readonly class TableNames
{
    /**
     * @param string $prefix `^[a-z][a-z0-9_]{0,15}$` or empty (checked by the configuration)
     */
    public function __construct(public string $prefix = 'nowo_')
    {
    }

    /**
     * The prefixed name of a base table (`split_ledger`, `split_member`, ...).
     */
    public function of(string $base): string
    {
        return $this->prefix . $base;
    }
}

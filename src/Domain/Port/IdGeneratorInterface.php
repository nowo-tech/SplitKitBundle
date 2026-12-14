<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Port;

/**
 * New internal ids (UUID v7, canonical lowercase).
 */
interface IdGeneratorInterface
{
    /**
     * A new id.
     */
    public function next(): string;
}

<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Testing\Support;

use Nowo\SplitKitBundle\Domain\Port\IdGeneratorInterface;

use function sprintf;

/**
 * Predictable canonical UUIDs for tests: `00000000-0000-7000-8000-000000000001`, `…0002`, ….
 */
final class SequentialIdGenerator implements IdGeneratorInterface
{
    /**
     * @param int $next the number before the first id (two generators on one database use distinct ranges)
     */
    public function __construct(private int $next = 0)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function next(): string
    {
        // @igor-ignore - test double, never a shared worker service.
        ++$this->next;

        return sprintf('00000000-0000-7000-8000-%012d', $this->next);
    }
}

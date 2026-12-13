<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Support;

use Nowo\SplitKitBundle\Domain\Port\IdGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * UUID v7 ids (time-ordered, canonical lowercase).
 */
final readonly class UuidV7IdGenerator implements IdGeneratorInterface
{
    /**
     * {@inheritDoc}
     */
    public function next(): string
    {
        return Uuid::v7()->toRfc4122();
    }
}

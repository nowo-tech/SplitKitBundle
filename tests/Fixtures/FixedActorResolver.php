<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Fixtures;

use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Port\SplitActorResolverInterface;

/**
 * Resolves a fixed actor (or none).
 */
final readonly class FixedActorResolver implements SplitActorResolverInterface
{
    public function __construct(private ?string $actor)
    {
    }

    public function current(): ?ActorRef
    {
        return $this->actor === null ? null : new ActorRef($this->actor);
    }
}

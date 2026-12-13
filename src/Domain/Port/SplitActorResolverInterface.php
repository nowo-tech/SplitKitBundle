<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Port;

use Nowo\SplitKitBundle\Domain\Model\ActorRef;

/**
 * The actor of a call without an explicit actor (default: the security user identifier, read on every call).
 */
interface SplitActorResolverInterface
{
    /**
     * The current actor, or null.
     */
    public function current(): ?ActorRef;
}

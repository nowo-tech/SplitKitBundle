<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Port;

use Nowo\SplitKitBundle\Domain\Model\ActorRef;

/**
 * An actor resolver that also maps a given security user to its actor. Implement it on the service of `actor_resolver`
 * when the security user identifier is not the actor ref (e-mail identifiers, member refs that are host UUIDs): the
 * guard, the voter and the default checker then bind a user to `actorFor($user)` instead of the identifier.
 */
interface SplitUserActorResolverInterface extends SplitActorResolverInterface
{
    /**
     * The actor of this security user (`object`: no framework type in a port), or null when the user cannot act on
     * ledgers. Must agree with {@see current()} for the user of the current token.
     */
    public function actorFor(object $user): ?ActorRef;
}

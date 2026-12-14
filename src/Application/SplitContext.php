<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application;

use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Model\Channel;

/**
 * Who calls and through which channel. Without a context, operations run on the HTTP channel with the actor of the
 * resolver (the security user identifier).
 */
final readonly class SplitContext
{
    /**
     * Builds the context.
     */
    public function __construct(public Channel $channel, public ?ActorRef $actor = null)
    {
    }

    /**
     * A controller call; null actor = the resolver's.
     */
    public static function http(?ActorRef $actor = null): self
    {
        return new self(Channel::Http, $actor);
    }

    /**
     * The host's own application code (DDD use cases) acting for `$actor`. A trusted channel: never build it from
     * request data (route parameters, headers, form fields); controllers use {@see http()}.
     */
    public static function host(ActorRef $actor): self
    {
        return new self(Channel::Host, $actor);
    }

    /**
     * A console command (`--actor`, or `system`). A trusted channel: never build it from request data.
     */
    public static function console(?ActorRef $actor = null): self
    {
        return new self(Channel::Console, $actor ?? ActorRef::system());
    }
}

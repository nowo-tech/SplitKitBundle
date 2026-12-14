<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Symfony\Security;

use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Port\SplitUserActorResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The default actor: the security user identifier (read on every call), or null without a user. An identifier that
 * is not exact text, or the reserved `system`, gives no actor.
 */
final readonly class SecurityActorResolver implements SplitUserActorResolverInterface
{
    /**
     * Builds the resolver.
     */
    public function __construct(private ?TokenStorageInterface $tokens = null)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function current(): ?ActorRef
    {
        return self::fromIdentifier($this->tokens?->getToken()?->getUserIdentifier());
    }

    /**
     * {@inheritDoc}
     */
    public function actorFor(object $user): ?ActorRef
    {
        return $user instanceof UserInterface ? self::fromIdentifier($user->getUserIdentifier()) : null;
    }

    /**
     * The actor of a user identifier, or null.
     */
    public static function fromIdentifier(?string $identifier): ?ActorRef
    {
        if ($identifier === null || $identifier === ActorRef::SYSTEM) {
            return null;
        }
        try {
            return new ActorRef($identifier);
        } catch (InvalidValueException) {
            return null;
        }
    }
}

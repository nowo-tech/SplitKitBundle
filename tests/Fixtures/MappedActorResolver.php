<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Tests\Fixtures;

use Nowo\SplitKitBundle\Domain\Model\ActorRef;
use Nowo\SplitKitBundle\Domain\Port\SplitUserActorResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A host resolver whose user identifiers (e-mail addresses) are not the actor refs: maps them through a table.
 */
final readonly class MappedActorResolver implements SplitUserActorResolverInterface
{
    /**
     * @param array<string, string> $actors user identifier ⇒ actor ref
     */
    public function __construct(private array $actors, private ?TokenStorageInterface $tokens = null)
    {
    }

    public function current(): ?ActorRef
    {
        $user = $this->tokens?->getToken()?->getUser();

        return $user instanceof UserInterface ? $this->actorFor($user) : null;
    }

    public function actorFor(object $user): ?ActorRef
    {
        $actor = $user instanceof UserInterface ? ($this->actors[$user->getUserIdentifier()] ?? null) : null;

        return $actor === null ? null : new ActorRef($actor);
    }
}

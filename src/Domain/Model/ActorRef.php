<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Stringable;

/**
 * Who performs an operation (the security user identifier, a host actor, or `--actor` in the console): 1–128 bytes of
 * exact text. `system` is reserved for the console without `--actor`.
 */
final readonly class ActorRef implements Stringable
{
    /** The reserved console actor. */
    public const SYSTEM = 'system';

    /**
     * The reserved console actor.
     */
    public static function system(): self
    {
        return new self(self::SYSTEM);
    }

    /**
     * @throws InvalidValueException
     */
    public function __construct(public string $value)
    {
        ExactText::assert($value, 128, 'actor_ref');
    }

    /**
     * Exact equality.
     */
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    /**
     * The reference.
     */
    public function __toString(): string
    {
        return $this->value;
    }
}

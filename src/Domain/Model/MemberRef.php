<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Stringable;

/**
 * The host id of a member (account or membership id): 1–128 bytes of exact text (REQ-SEC-006). Hosts with UUIDs pass the
 * canonical lowercase hyphenated form, whose byte order equals the `BINARY(16)` order (Q-SPL-5): ties and leftover
 * units follow that byte order.
 */
final readonly class MemberRef implements Stringable
{
    /**
     * Byte order of two refs (`strcmp`), the order of every tie in the bundle (Q-SPL-5).
     */
    public function compare(self $other): int
    {
        return strcmp($this->value, $other->value) <=> 0;
    }

    /**
     * @throws InvalidValueException
     */
    public function __construct(public string $value)
    {
        ExactText::assert($value, 128, 'member_ref');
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

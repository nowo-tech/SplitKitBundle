<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Stringable;

/**
 * The host id of a ledger (Quedamos plan UUID, a group id): 1–128 bytes of exact text (REQ-SEC-006), compared with `===`.
 */
final readonly class LedgerRef implements Stringable
{
    /**
     * @throws InvalidValueException
     */
    public function __construct(public string $value)
    {
        ExactText::assert($value, 128, 'ledger_ref');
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

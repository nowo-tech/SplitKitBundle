<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;

/**
 * A revision number (≥ 1) of a ledger or an expense.
 */
final readonly class Revision
{
    /**
     * @throws InvalidValueException
     */
    public function __construct(public int $value)
    {
        if ($value < 1) {
            throw new InvalidValueException('revision');
        }
    }

    /**
     * The first revision.
     */
    public static function first(): self
    {
        return new self(1);
    }

    /**
     * The next revision.
     */
    public function next(): self
    {
        return new self($this->value + 1);
    }
}

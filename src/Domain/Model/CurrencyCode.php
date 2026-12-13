<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Stringable;

/**
 * ISO 4217 alphabetic code, exact (`eur` is refused).
 */
final readonly class CurrencyCode implements Stringable
{
    /**
     * @throws InvalidValueException
     */
    public function __construct(public string $value)
    {
        if (preg_match('/\A[A-Z]{3}\z/D', $value) !== 1) {
            throw new InvalidValueException('currency');
        }
    }

    /**
     * Exact equality.
     */
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    /**
     * The code.
     */
    public function __toString(): string
    {
        return $this->value;
    }
}

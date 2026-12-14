<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;

/**
 * The ISO 4217 exponent of a ledger currency (0–3): EUR 2, JPY 0, KWD 3.
 */
final readonly class MinorUnits
{
    /**
     * @throws InvalidValueException
     */
    public function __construct(public int $value)
    {
        if ($value < 0 || $value > 3) {
            throw new InvalidValueException('minor_units');
        }
    }

    /**
     * 10 to the exponent.
     */
    public function factor(): int
    {
        return 10 ** $this->value;
    }
}

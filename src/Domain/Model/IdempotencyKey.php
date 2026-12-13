<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;
use Stringable;

/**
 * A client idempotency key (`Idempotency-Key`): 1–255 printable ASCII characters, exact.
 */
final readonly class IdempotencyKey implements Stringable
{
    /**
     * @throws InvalidValueException
     */
    public function __construct(public string $value)
    {
        if (preg_match('/\A[\x21-\x7E]{1,255}\z/D', $value) !== 1) {
            throw new InvalidValueException('idempotency_key');
        }
    }

    /**
     * The key.
     */
    public function __toString(): string
    {
        return $this->value;
    }
}

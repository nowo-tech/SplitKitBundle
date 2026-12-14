<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_010`: changing the currency or exponent of a ledger that has expenses or settlements (or ensuring it with another one).
 */
final class CurrencyChangeRefusedException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_010';

    /**
     * Builds the exception.
     */
    public function __construct()
    {
        parent::__construct(self::CODE, 'split_kit.error.currency_change_refused');
    }

    /**
     * {@inheritDoc}
     */
    public function httpStatus(): int
    {
        return 409;
    }

    /**
     * {@inheritDoc}
     */
    public function exitCode(): int
    {
        return 3;
    }
}

<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_013`: the balances of a ledger would not add up to zero after a write (bug guard: the unit rolls back).
 */
final class LedgerInvariantBrokenException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_013';

    /**
     * Builds the exception.
     */
    public function __construct()
    {
        parent::__construct(self::CODE, 'split_kit.error.ledger_invariant_broken');
    }

    /**
     * {@inheritDoc}
     */
    public function httpStatus(): int
    {
        return 500;
    }

    /**
     * {@inheritDoc}
     */
    public function exitCode(): int
    {
        return 1;
    }
}

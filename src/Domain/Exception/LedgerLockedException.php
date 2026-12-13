<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_009`: an expense or settlement write on a `Locked` ledger.
 */
final class LedgerLockedException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_009';

    /**
     * Builds the exception.
     */
    public function __construct()
    {
        parent::__construct(self::CODE, 'split_kit.error.ledger_locked');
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

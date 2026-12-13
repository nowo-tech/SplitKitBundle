<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_006`: correcting or voiding a voided expense, or voiding a voided settlement.
 */
final class AlreadyVoidedException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_006';

    /**
     * Builds the exception.
     */
    public function __construct()
    {
        parent::__construct(self::CODE, 'split_kit.error.already_voided');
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

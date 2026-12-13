<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_004`: a total or settlement amount ≤ 0 or above `limits.max_amount_minor`, or an amount text that does not parse.
 */
final class AmountOutOfRangeException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_004';

    /**
     * Builds the exception.
     *
     * @param int $maxMinor the configured maximum (0 for a parse error)
     */
    public function __construct(int $maxMinor = 0)
    {
        parent::__construct(self::CODE, 'split_kit.error.amount_out_of_range', ['maxMinor' => $maxMinor]);
    }

    /**
     * {@inheritDoc}
     */
    public function httpStatus(): int
    {
        return 422;
    }

    /**
     * {@inheritDoc}
     */
    public function exitCode(): int
    {
        return 2;
    }
}

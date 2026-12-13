<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_007`: the amount is above the pending amount of the pair (Q-SPL-3), or nothing is pending.
 */
final class SettlementExceedsPendingException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_007';

    /**
     * Builds the exception.
     *
     * @param int $pendingMinor what the pair may still settle
     */
    public function __construct(public readonly int $pendingMinor)
    {
        parent::__construct(self::CODE, 'split_kit.error.settlement_exceeds_pending', ['pendingMinor' => $pendingMinor]);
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

<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_011`: leaving with a non-zero balance while `members.leave_requires_zero`.
 */
final class MemberHasBalanceException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_011';

    /**
     * Builds the exception.
     *
     * @param int $netMinor the member's balance
     */
    public function __construct(int $netMinor)
    {
        parent::__construct(self::CODE, 'split_kit.error.member_has_balance', ['netMinor' => $netMinor]);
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

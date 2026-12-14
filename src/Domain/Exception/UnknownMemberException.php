<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_002`: a payer, participant or party is not a member of the ledger, or not `Active` where it must be.
 */
final class UnknownMemberException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_002';

    /**
     * Builds the exception.
     *
     * @param string $role static role of the member in the input (`payer`, `participant`, `from`, `to`, `member`)
     */
    public function __construct(string $role)
    {
        parent::__construct(self::CODE, 'split_kit.error.unknown_member', ['role' => $role]);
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

<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_015`: the ledger already has `limits.max_members_per_ledger` members.
 */
final class LedgerFullException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_015';

    /**
     * Builds the exception.
     *
     * @param int $maxMembers the configured maximum
     */
    public function __construct(int $maxMembers)
    {
        parent::__construct(self::CODE, 'split_kit.error.ledger_full', ['maxMembers' => $maxMembers]);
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

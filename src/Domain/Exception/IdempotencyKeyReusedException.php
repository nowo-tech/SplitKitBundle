<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_008`: the same (ledger, actor, operation, key) with another request.
 */
final class IdempotencyKeyReusedException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_008';

    /**
     * Builds the exception.
     */
    public function __construct()
    {
        parent::__construct(self::CODE, 'split_kit.error.idempotency_key_reused');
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

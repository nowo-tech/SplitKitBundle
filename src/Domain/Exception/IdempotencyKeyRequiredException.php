<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_017`: the operation is listed in `idempotency.required_for` and no key was given.
 */
final class IdempotencyKeyRequiredException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_017';

    /**
     * Builds the exception.
     */
    public function __construct()
    {
        parent::__construct(self::CODE, 'split_kit.error.idempotency_key_required');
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

<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_005`: the expected revision is not the current one (412 when it came from `If-Match` in the 0.2 API).
 */
final class StaleRevisionException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_005';

    /**
     * Builds the exception.
     *
     * @param int $currentRevision the current revision
     */
    public function __construct(int $currentRevision)
    {
        parent::__construct(self::CODE, 'split_kit.error.stale_revision', ['currentRevision' => $currentRevision]);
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

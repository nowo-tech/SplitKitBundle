<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_016`: an expense or settlement id that is not in the ledger.
 */
final class FactNotFoundException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_016';

    /**
     * Builds the exception.
     *
     * @param 'expense'|'settlement' $kind
     */
    public function __construct(string $kind)
    {
        parent::__construct(self::CODE, 'split_kit.error.fact_not_found', ['kind' => $kind]);
    }

    /**
     * {@inheritDoc}
     */
    public function httpStatus(): int
    {
        return 404;
    }

    /**
     * {@inheritDoc}
     */
    public function exitCode(): int
    {
        return 2;
    }
}

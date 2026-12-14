<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_003`: the split input is invalid (contract section 7). `rule` is one of the constants; the parameters carry
 * amounts only.
 */
final class InvalidSplitException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_003';

    public const NO_PARTICIPANTS       = 'no_participants';
    public const DUPLICATE_PARTICIPANT = 'duplicate_participant';
    public const EXACT_SUM_MISMATCH    = 'exact_sum_mismatch';
    public const PERCENT_SUM           = 'percent_sum_not_10000';
    public const ZERO_TOTAL_WEIGHT     = 'zero_total_weight';
    public const NEGATIVE_VALUE        = 'negative_value';
    public const VALUE_NOT_ALLOWED     = 'value_not_allowed';
    public const VALUE_MISSING         = 'value_missing';
    public const VALUE_OUT_OF_RANGE    = 'value_out_of_range';
    public const TOO_MANY_PARTICIPANTS = 'too_many_participants';

    /**
     * Builds the exception.
     *
     * @param array<string, int> $amounts scalar parameters (`sumMinor`, `totalMinor`, `max`)
     */
    public function __construct(public readonly string $rule, array $amounts = [])
    {
        parent::__construct(self::CODE, 'split_kit.error.invalid_split.' . $rule, ['rule' => $rule] + $amounts);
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

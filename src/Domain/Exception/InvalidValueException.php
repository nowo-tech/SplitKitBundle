<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

/**
 * `SPLIT_014`: an identifier, key, code or text does not meet its rule (exact text, UUID, ISO code, length).
 */
final class InvalidValueException extends SplitKitException
{
    /** Stable error code. */
    public const CODE = 'SPLIT_014';

    /**
     * Builds the exception.
     *
     * @param string $field static name of the field, never its value
     */
    public function __construct(public readonly string $field)
    {
        parent::__construct(self::CODE, 'split_kit.error.invalid_value', ['field' => $field]);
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

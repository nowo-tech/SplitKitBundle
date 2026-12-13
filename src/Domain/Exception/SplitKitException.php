<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Exception;

use RuntimeException;
use Throwable;

/**
 * Base of every bundle error (contract section 5.5). The message is a static translation key of the domain
 * `NowoSplitKitBundle`; parameters are scalars (amounts, rule names, field names), never labels, notes or refs.
 */
abstract class SplitKitException extends RuntimeException
{
    /**
     * @param array<string, int|string> $parameters translation parameters
     */
    public function __construct(
        private readonly string $errorCode,
        string $messageKey,
        private readonly array $parameters = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($messageKey, 0, $previous);
    }

    /**
     * The stable error code (`SPLIT_0xx`, `ACCESS_00x`).
     */
    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * Translation parameters.
     *
     * @return array<string, int|string>
     */
    public function parameters(): array
    {
        return $this->parameters;
    }

    /**
     * HTTP status of the UI and the API (0.2).
     */
    abstract public function httpStatus(): int;

    /**
     * Exit code of the console commands.
     */
    abstract public function exitCode(): int;
}

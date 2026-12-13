<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Application\Internal;

use Nowo\SplitKitBundle\Domain\Model\IdempotencyKey;
use Nowo\SplitKitBundle\Domain\Model\OperationName;
use Nowo\SplitKitBundle\Domain\Support\CanonicalJson;

/**
 * The idempotency data of one call: operation, key and the request hash of the canonical input.
 *
 * @internal
 */
final readonly class Idempotency
{
    /** The request hash (SHA-256 hex). */
    public string $hash;

    /**
     * @param array<string, mixed> $canonical the canonical input
     */
    public function __construct(public OperationName $operation, public IdempotencyKey $key, array $canonical)
    {
        $this->hash = CanonicalJson::hash(['operation' => $operation->value] + $canonical);
    }
}

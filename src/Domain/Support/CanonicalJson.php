<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Support;

use function is_array;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const SORT_STRING;

/**
 * Canonical JSON (keys sorted recursively, no escaped slashes or unicode) and its SHA-256: the request hash of the
 * idempotency records.
 *
 * @internal
 */
final class CanonicalJson
{
    /**
     * SHA-256 (hex) of the canonical JSON of `$data`.
     *
     * @param array<array-key, mixed> $data
     */
    public static function hash(array $data): string
    {
        return hash('sha256', json_encode(self::sort($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * Sorts maps by key, recursively (lists keep their order).
     */
    private static function sort(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sort(...), $value);
    }
}

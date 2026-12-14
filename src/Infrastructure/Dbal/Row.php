<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use DateTimeZone;
use UnexpectedValueException;

use function is_int;
use function is_string;

/**
 * Strict conversion of DBAL column values: integers from `int` or a decimal digit string only (no silent overflow,
 * contract section 6), date-times from the stored `Y-m-d H:i:s` UTC text.
 *
 * @internal
 */
final class Row
{
    /**
     * A string column.
     *
     * @throws UnexpectedValueException
     */
    public static function string(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }

        throw new UnexpectedValueException('Unexpected column value.');
    }

    /**
     * A nullable string column.
     *
     * @throws UnexpectedValueException
     */
    public static function nullableString(mixed $value): ?string
    {
        return $value === null ? null : self::string($value);
    }

    /**
     * An integer column (BIGINT may arrive as a digit string).
     *
     * @throws UnexpectedValueException
     */
    public static function int(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/\A-?\d{1,18}\z/D', $value) === 1) {
            return (int) $value;
        }

        throw new UnexpectedValueException('Unexpected integer column value.');
    }

    /**
     * A date-time column (UTC).
     *
     * @throws UnexpectedValueException
     */
    public static function date(mixed $value): DateTimeImmutable
    {
        $text = substr(self::string($value), 0, 19);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $text, new DateTimeZone('UTC'));
        if (!$date instanceof DateTimeImmutable) {
            throw new UnexpectedValueException('Unexpected date-time column value.');
        }

        return $date;
    }

    /**
     * A nullable date-time column.
     *
     * @throws UnexpectedValueException
     */
    public static function nullableDate(mixed $value): ?DateTimeImmutable
    {
        return $value === null ? null : self::date($value);
    }

    /**
     * A nullable `Y-m-d` column.
     *
     * @throws UnexpectedValueException
     */
    public static function nullableDay(mixed $value): ?string
    {
        return $value === null ? null : substr(self::string($value), 0, 10);
    }
}

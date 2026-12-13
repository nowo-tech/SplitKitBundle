<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

use Nowo\SplitKitBundle\Domain\Exception\InvalidValueException;

use function strlen;

/**
 * Exact identifier text (REQ-SEC-006, contract section 5.1): 1..max bytes of valid UTF-8, no control or format
 * characters (ZWSP, BOM, bidi controls), no leading or trailing whitespace (NBSP included). Never trimmed, folded or
 * normalised: values are compared byte for byte.
 *
 * @internal
 */
final class ExactText
{
    /**
     * Whether `$value` is acceptable exact text.
     */
    public static function isValid(string $value, int $maxBytes): bool
    {
        $length = strlen($value);
        if ($length === 0 || $length > $maxBytes || preg_match('//u', $value) !== 1) {
            return false;
        }
        if (preg_match('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', $value) === 1) {
            return false;
        }

        return preg_match('/\A[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]|[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]\z/u', $value) !== 1;
    }

    /**
     * Asserts exact text.
     *
     * @param string $field static name of the field (never the value)
     *
     * @throws InvalidValueException
     */
    public static function assert(string $value, int $maxBytes, string $field): string
    {
        if (!self::isValid($value, $maxBytes)) {
            throw new InvalidValueException($field);
        }

        return $value;
    }

    /**
     * Asserts optional free text (labels, notes, reasons): null, or 1..max characters of valid UTF-8 without control,
     * zero-width or bidi characters and without edge whitespace, so stored text is what the user sees.
     *
     * @param string $field static name of the field
     *
     * @throws InvalidValueException
     */
    public static function freeText(?string $value, int $maxChars, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        if (preg_match('//u', $value) !== 1 || $value === '' || mb_strlen($value, 'UTF-8') > $maxChars
            || preg_match('/[\p{Cc}\x{2028}\x{2029}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', $value) === 1
            || preg_match('/\A\s|\s\z/u', $value) === 1) {
            throw new InvalidValueException($field);
        }

        return $value;
    }
}

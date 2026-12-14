<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Money;

use Nowo\SplitKitBundle\Domain\Exception\AmountOutOfRangeException;
use Nowo\SplitKitBundle\Domain\Model\DecimalStyle;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;

/**
 * Parses a typed amount into minor units without floats (contract section 6, F9): up to 15 integer digits, an
 * optional fraction of at most the currency exponent after the locale separator; no sign, no thousands separators, no
 * exponent. Input is never rounded: `100,015` with exponent 2 is refused.
 */
final class MinorAmountParser
{
    /**
     * `"100,01"` (comma, exponent 2) ⇒ `10001`.
     *
     * @throws AmountOutOfRangeException when the text does not parse
     */
    public static function parse(string $input, MinorUnits $exponent, DecimalStyle $style): int
    {
        $fraction = $exponent->value > 0 ? '(?:' . preg_quote($style->value, '/') . '(\d{1,' . $exponent->value . '}))?' : '';
        if (preg_match('/\A(\d{1,15})' . $fraction . '\z/D', $input, $match) !== 1) {
            throw new AmountOutOfRangeException();
        }
        $decimals = str_pad($match[2] ?? '', $exponent->value, '0');

        return (int) $match[1] * $exponent->factor() + (int) ('0' . $decimals);
    }
}

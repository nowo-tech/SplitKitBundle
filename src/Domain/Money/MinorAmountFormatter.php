<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Money;

use Nowo\SplitKitBundle\Domain\Model\DecimalStyle;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;

use const STR_PAD_LEFT;

/**
 * Plain display of minor units (`10001`, exponent 2, comma ⇒ `100,01`; negative with a leading `-`). Hosts that need
 * grouping or a currency symbol format with ICU from the same integer.
 */
final class MinorAmountFormatter
{
    /**
     * The amount as text.
     */
    public static function format(int $minor, MinorUnits $exponent, DecimalStyle $style): string
    {
        $sign     = $minor < 0 ? '-' : '';
        $absolute = $minor < 0 ? -$minor : $minor;
        if ($exponent->value === 0) {
            return $sign . $absolute;
        }

        return $sign . intdiv($absolute, $exponent->factor()) . $style->value . str_pad((string) ($absolute % $exponent->factor()), $exponent->value, '0', STR_PAD_LEFT);
    }
}

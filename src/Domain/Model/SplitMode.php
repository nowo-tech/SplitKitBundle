<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Model;

/**
 * How an expense total is split among its participants (contract section 7).
 */
enum SplitMode: string
{
    /** Equal parts; leftover units to the first members in id byte order. */
    case Equal = 'equal';
    /** Exact minor amounts that add up to the total. */
    case Exact = 'exact';
    /** Basis points (1 bp = 0.01 %) that add up to 10 000; largest-remainder rounding. */
    case Percentage = 'percentage';
    /** Share counts; largest-remainder rounding. */
    case Shares = 'shares';
}

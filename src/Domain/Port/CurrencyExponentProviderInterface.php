<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Domain\Port;

use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;

/**
 * The ISO 4217 exponent of a currency, when known (CurrencyKit bridge). A ledger created with another exponent is
 * refused.
 */
interface CurrencyExponentProviderInterface
{
    /**
     * The exponent, or null when the currency is unknown to the provider.
     */
    public function minorUnits(CurrencyCode $currency): ?MinorUnits;
}

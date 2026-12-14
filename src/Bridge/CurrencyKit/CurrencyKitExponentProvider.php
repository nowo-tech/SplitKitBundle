<?php

declare(strict_types=1);

namespace Nowo\SplitKitBundle\Bridge\CurrencyKit;

use Nowo\CurrencyKitBundle\Domain\Port\CurrencyCatalogueInterface;
use Nowo\SplitKitBundle\Domain\Model\CurrencyCode;
use Nowo\SplitKitBundle\Domain\Model\MinorUnits;
use Nowo\SplitKitBundle\Domain\Port\CurrencyExponentProviderInterface;

/**
 * The ISO 4217 exponent from CurrencyKit's catalogue (auto when CurrencyKitBundle is installed): a ledger created with
 * another exponent is refused. Unknown codes and exponents above 3 give no answer (the ledger's own value stays).
 */
final readonly class CurrencyKitExponentProvider implements CurrencyExponentProviderInterface
{
    /**
     * Builds the provider.
     */
    public function __construct(private CurrencyCatalogueInterface $catalogue)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function minorUnits(CurrencyCode $currency): ?MinorUnits
    {
        if (!$this->catalogue->exists($currency->value)) {
            return null;
        }
        $exponent = $this->catalogue->get($currency->value)->minorUnits();

        return $exponent <= 3 ? new MinorUnits($exponent) : null;
    }
}

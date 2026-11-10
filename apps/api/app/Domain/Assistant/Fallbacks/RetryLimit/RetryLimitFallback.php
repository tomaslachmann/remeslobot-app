<?php

namespace App\Domain\Assistant\Fallbacks\RetryLimit;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\FallbackModule;

/**
 * Strop vrácených odpovědí (#923): režim nepřijal ani odpověď po posledním dalším pokusu, který jádro
 * pustí. Jako strop nástrojů: tah odvedl, co mohl, a skončí jako hotový; zbytek předá řemeslníkovi
 * a zákazník dostane šablonu předání.
 */
final readonly class RetryLimitFallback extends FallbackModule
{
    public function reason(): FallbackReason
    {
        return FallbackReason::RetryLimit;
    }

    public function failed(): bool
    {
        return false;
    }

    public function tellsCustomer(): bool
    {
        return true;
    }
}

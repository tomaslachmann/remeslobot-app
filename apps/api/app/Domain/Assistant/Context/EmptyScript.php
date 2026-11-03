<?php

namespace App\Domain\Assistant\Context;

use Carbon\CarbonImmutable;

/**
 * Prázdný scénář, dokud #104 nezapojí skutečný z #28: parťák zákazníkovi nic sám neslíbí
 * a všechno mimo scénář předá řemeslníkovi.
 */
final readonly class EmptyScript implements Script
{
    public function for(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): string
    {
        return 'Scénář je prázdný: žádnou cenu, termín ani jiný slib zákazníkovi sám neříkej, předej to řemeslníkovi.';
    }
}

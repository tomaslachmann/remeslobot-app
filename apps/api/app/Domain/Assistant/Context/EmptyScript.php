<?php

namespace App\Domain\Assistant\Context;

use Carbon\CarbonImmutable;

/**
 * Prázdný scénář: parťák zákazníkovi nic sám neslíbí a všechno mimo scénář předá řemeslníkovi.
 *
 * TODO(#28): nahradit skutečným `Script::for` (potvrzené položky ceníku, volné časy zaměření,
 * otázky oboru a šablony s `id`); vázání je v `AssistantServiceProvider`.
 */
final readonly class EmptyScript implements Script
{
    public function for(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): string
    {
        return 'Scénář je prázdný: žádnou cenu, termín ani jiný slib zákazníkovi sám neříkej, předej to řemeslníkovi.';
    }
}

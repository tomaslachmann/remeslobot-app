<?php

namespace App\Domain\Crystallization\Values\NewJob;

use App\Domain\Crystallization\Values\StructuredValue;

/**
 * Značka „nová zakázka podle `about`“ (#1163, rozhodnutí manažera v #269): člověk bloku otevřenou
 * zakázku nemá. Nic nezakládá; zakázku pojmenovanou podle `about` založí až návrh (#1164).
 * Nese člověka, pro kterého vznikla (`null` u nového člověka). Vyplní ji jen kód po domluvení,
 * model ji nevidí.
 */
final readonly class NewJobValue extends StructuredValue
{
    public const string NAME = 'new_job';

    public function name(): string
    {
        return self::NAME;
    }

    public function properties(): array
    {
        return ['person_id' => ['type' => ['string', 'null'], 'description' => 'id člověka, pro kterého kód značku doplnil']];
    }
}

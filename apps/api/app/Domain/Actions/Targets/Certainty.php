<?php

namespace App\Domain\Actions\Targets;

/** Jak jistě se úkon entity týká ({@see Target}). */
enum Certainty: string
{
    /** Týká se právě jí. */
    case Exact = 'exact';

    /** Týká se něčeho užšího uvnitř ní a neví se čeho: zpráva zákazníkovi, u které se neví, o které jeho zakázce je. */
    case Within = 'within';
}

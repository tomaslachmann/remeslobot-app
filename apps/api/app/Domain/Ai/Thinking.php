<?php

namespace App\Domain\Ai;

/**
 * Přemýšlení modelu před odpovědí. Co který model umí, ví překladač; kombinaci, kterou model
 * neumí, odmítne ještě před odesláním requestu.
 */
enum Thinking: string
{
    /** Bez přemýšlení. Jen modely, které ho umí vypnout. */
    case Off = 'off';

    /** Nejméně přemýšlení, které model dovolí (u modelu, který ho umí vypnout, žádné). */
    case Minimal = 'minimal';

    /** Model sám rozhodne, kdy a jak dlouho přemýšlet. */
    case Adaptive = 'adaptive';
}

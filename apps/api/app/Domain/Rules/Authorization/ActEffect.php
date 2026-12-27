<?php

namespace App\Domain\Rules\Authorization;

/** Koho se úkon dotkne ({@see Act}, ADR 0051). Účinek směrem ke členovi firmy přidá etapa, která ho začne číst. */
enum ActEffect
{
    /** Zápis v systému: činnost Báry (podržení termínu, vystavení dokladu). */
    case Internal;

    /** Něco odejde ven: zpráva zákazníkovi. */
    case Outward;
}

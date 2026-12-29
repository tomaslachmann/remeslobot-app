<?php

namespace App\Domain\Actions\Targets;

/** Koho se úkon dotkne (ADR 0051). Účinek směrem ke členovi firmy přidá etapa, která ho začne číst. */
enum Effect: string
{
    /** Zápis v systému: činnost Báry (podržení termínu, vystavení dokladu). */
    case Internal = 'internal';

    /** Něco odejde ven: zpráva zákazníkovi, e-mail účetní. */
    case Outward = 'outward';
}

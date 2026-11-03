<?php

namespace App\Domain\People;

/**
 * Jak parťák jedná s člověkem (`persons.assistant_mode`): běžně, nebo „mluvím jen já“
 * (`silent`, #43): zákazník dostane jen šablonu předání a odpověď jde řemeslníkovi jako návrh
 * (návrh §1.3). Stejné hodnoty hlídá CHECK `persons_assistant_mode_check`.
 */
enum AssistantMode: string
{
    case Normal = 'normal';
    case Silent = 'silent';
}

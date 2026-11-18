<?php

namespace App\Domain\People;

use App\Domain\People\Actions\SetReplyMode;

/**
 * Jak parťák jedná s člověkem (`persons.reply_mode`): běžně, nebo „mluvím jen já“
 * (`silent`, #43): zákazník dostane jen šablonu předání a odpověď jde řemeslníkovi jako návrh
 * (návrh §1.3). Stejné hodnoty hlídá CHECK `persons_reply_mode_check`. Přepíná ho řemeslník
 * v místnosti ({@see SetReplyMode}, #182); #36 jen hlídá, co v režimu smí ven.
 *
 * Moje rozhodnutí (implementace, #36): režim je u člověka, ne u místnosti, a jmenuje se
 * `ReplyMode`, aby se nepletl s režimem tahu (`Assistant\AssistantMode`).
 */
enum ReplyMode: string
{
    case Normal = 'normal';
    case Silent = 'silent';
}

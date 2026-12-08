<?php

namespace App\Domain\Rules;

/**
 * Stav dohody (datový model §9.6). Nová dohoda je `active`. `ended` je dohoda, která skončila bez náhrady: ukončil ji
 * řemeslník (`EndRule`, #1616), ukončila ji nová odporující dohoda, nebo při sloučení lidí platí shodná dohoda
 * výsledného. `disabled_auto` zavede samovypnutí volné věty (#433).
 * Stejné hodnoty hlídá CHECK `rules_state_check`.
 */
enum RuleState: string
{
    case Active = 'active';
    case Ended = 'ended';
    case DisabledAuto = 'disabled_auto';
}

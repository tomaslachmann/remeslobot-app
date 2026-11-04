<?php

namespace App\Domain\Rules;

/**
 * Stav dohody (datový model §9.6). `ended` a `disabled_auto` zavedou navazující tickety
 * (vypínač v šuplíku #262, samovypnutí volné věty #433); #259 zakládá jen `active`.
 * Stejné hodnoty hlídá CHECK `rules_state_check`.
 */
enum RuleState: string
{
    case Active = 'active';
    case Ended = 'ended';
    case DisabledAuto = 'disabled_auto';
}

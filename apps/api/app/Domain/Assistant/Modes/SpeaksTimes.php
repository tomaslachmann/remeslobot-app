<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Assistant\ToolTimes\ToolTimes;
use App\Domain\Assistant\ToolTimes\WrittenToolTimes;

/**
 * Režim, který si podobu časů ve výsledcích nástrojů vybírá sám (hovor mluvenou, #1020). Režim bez rozhraní má psanou
 * ({@see WrittenToolTimes}). Nástroje se podle režimu nevětví, podobu jim dá {@see TurnModes::toolTimesOf()}.
 * TODO(#1019): implementuje ho `PhoneMode`.
 */
interface SpeaksTimes extends TurnMode
{
    public function toolTimes(): ToolTimes;
}

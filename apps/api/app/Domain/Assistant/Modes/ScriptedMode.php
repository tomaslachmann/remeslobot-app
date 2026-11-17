<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnInputs;

/**
 * Režim, ve kterém parťák mluví se zákazníkem jménem firmy: jen ten dostane ve vrstvě 4 scénář
 * (návrh §1.2, §2.2). `tradesman` ho nemá: tvrzení `tradesman_said` se porovnává s diktátem,
 * ne se scénářem, a kalendář čte nástroji.
 *
 * TODO(#45): hovor, až bude mít modul režimu. TODO(#227): Hlídač, až bude zákazníkovi psát přes `reply_customer`.
 */
interface ScriptedMode extends TurnMode
{
    /**
     * Co má parťák vědět o začátku své odpovědi v tomto tahu (vrstva 5 kontextu, před daty
     * subjektu), nebo `null`, když k němu nic není.
     */
    public function openingBrief(AssistantTurn $turn, TurnInputs $inputs): ?string;
}

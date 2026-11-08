<?php

namespace App\Domain\Rooms\Outbound\Questions\Notes;

use App\Domain\Company\Persona\AssistantPersona;

/** Věta od Báry v rozhovoru poté, co vrácení přiřazení zavřelo karty stejného druhu (#692). */
interface ClosingNote
{
    /** Karty se stejnou skupinou dostanou při jednom vrácení jednu větu. */
    public function group(): string;

    public function sentence(AssistantPersona $persona, int $count): string;
}

<?php

namespace App\Domain\Actions\Ceiling;

use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Akce, která se týká zákazníka (termín jeho zakázky, zpráva jeho místnosti…): pod stropem verdiktu
 * ({@see VerdictCeiling}) `Actions::run` ověří, že je to zákazník, pro kterého brána rozhodla,
 * a rozhodne třídu rizika v jeho rozsahu. Akce bez zákazníka nese {@see ConcernsNoCustomer}.
 * Akce, která nedeklaruje ani jedno, pod stropem povolení oblasti nedostane (fail-closed);
 * architektonický test hlídá, že ho deklaruje každá akce, která se na povolení ptá.
 */
interface ConcernsCustomer
{
    /**
     * Zákazník, kterého se akce týká, z agregátu načteného ve firmě akce (zakázka termínu,
     * místnost zprávy), nikdy ze vstupu, který by mohl tvrdit model; `null` = agregát zákazníka
     * nemá (místnost bez člověka), pod stropem s rozsahem zákazníka je pak mimo rozsah. Volá ho
     * `Actions::run` v kontextu firmy dřív, než akci provede.
     *
     * @throws ModelNotFoundException cizí nebo neexistující agregát (404, jako akce sama)
     */
    public function customerId(): ?string;
}

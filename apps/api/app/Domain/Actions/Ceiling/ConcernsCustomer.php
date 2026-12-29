<?php

namespace App\Domain\Actions\Ceiling;

use App\Domain\Actions\Targets\HasTargets;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Akce, která se týká zákazníka (termín jeho zakázky, zpráva jeho místnosti…): pod stropem verdiktu
 * ({@see VerdictCeiling}) `Actions::run` ověří, že je to zákazník, pro kterého brána rozhodla.
 * Akce bez zákazníka nese {@see ConcernsNoCustomer}; architektonický test hlídá, že jedno z obojího
 * deklaruje každá akce, která se na povolení ptá. Povolení oblasti podle něj nerozhoduje: čeho se akce
 * týká pro dohody, říká {@see HasTargets}.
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

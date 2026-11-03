<?php

namespace App\Domain\Actions\Ceiling;

use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Akce, která se týká zákazníka (termín jeho zakázky…): pod stropem verdiktu ({@see VerdictCeiling})
 * `Actions::run` ověří, že je to zákazník, pro kterého brána rozhodla, a rozhodne třídu rizika
 * v jeho rozsahu. Akce bez téhle značky se týká „žádného zákazníka“: platí pro ni jen povolení
 * oblasti pro všechny zákazníky.
 *
 * TODO(#345): akce, které spustí nástroje zákaznického režimu (`QueueMessage` u `reply_customer`),
 * zákazníka deklarují taky, jinak je pod povolením pro jednoho zákazníka strop nepustí.
 */
interface ConcernsCustomer
{
    /**
     * Zákazník, kterého se akce týká, z agregátu načteného ve firmě akce (zakázka termínu), nikdy
     * ze vstupu, který by mohl tvrdit model; `null` = akce bez zákazníka. Volá ho `Actions::run`
     * v kontextu firmy dřív, než akci provede.
     *
     * @throws ModelNotFoundException cizí nebo neexistující agregát (404, jako akce sama)
     */
    public function customerId(): ?string;
}

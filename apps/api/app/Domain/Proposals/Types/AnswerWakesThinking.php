<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Events\ProposalSettled;

/**
 * Karta, jejíž odpověď myšlení potřebuje, i když ji samo nepoložilo a zákazníkovi se nepředává (#1522, review #2218
 * S2): poznámka zákazníka o penězích drží připomínku platby, a tak se Bára po odpovědi řemeslníka nad zákazníkem
 * zamyslí, jestli připomenout znovu. Schopnost má druh návrhu, který ji předá obsahu karty, i obsah sám (stejně jako
 * {@see CarriesCustomerWords}); kdo ji nemá, odpovědí myšlení nebudí. Jádro se podle druhu nevětví, jen se ptá
 * ({@see ProposalSettled}). Co řemeslník odpověděl, kód nečte: odpověď dostane Bára ve složce.
 */
interface AnswerWakesThinking
{
    /**
     * Budí odpověď na kartu s obsahem `$payload` myšlení nad subjektem karty?
     *
     * @param  array<string, mixed>  $payload  uložený obsah
     */
    public function answerWakesThinking(array $payload): bool;
}

<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Events\ProposalSettled;

/**
 * Karta, jejíž odpověď myšlení potřebuje, i když ji samo nepoložilo a zákazníkovi se nepředává (#1522, review #2218
 * S2): otázka, jestli zákazník zaplatil, drží připomínku platby, a tak se Bára po odpovědi řemeslníka nad zákazníkem
 * zamyslí, jestli připomenout znovu; po volbě, která všechno vyřídila sama, ne. Schopnost má druh návrhu, který ji předá obsahu karty, i obsah sám (stejně jako
 * {@see CarriesCustomerWords}); kdo ji nemá, odpovědí myšlení nebudí. Jádro se podle druhu nevětví, jen se ptá
 * ({@see ProposalSettled}). Vlastní slova řemeslníka kód nečte: odpověď dostane Bára ve složce.
 */
interface AnswerWakesThinking
{
    /**
     * Budí odpověď `$answer` na kartu s obsahem `$payload` myšlení nad subjektem karty? Volbu pozná karta podle
     * hodnoty, kterou jí dal kód; slova řemeslníka nečte.
     *
     * @param  array<string, mixed>  $payload  uložený obsah
     * @param  array<string, mixed>  $answer  uložená odpověď
     */
    public function answerWakesThinking(array $payload, array $answer): bool;
}

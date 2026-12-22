<?php

namespace App\Domain\Proposals\Types;

/**
 * Karta, jejíž volba sama neříká, co znamená (#1522, živá zkouška #2218): hodnotu `discard` u poznámky zákazníka
 * o penězích Bára četla jako „nepřipomínej“. Volba proto do složky nejde jako holá hodnota, ale jako fakt, co jí
 * řemeslník rozhodl a co ne. Schopnost má druh návrhu, který ji předá obsahu karty, i obsah sám (stejně jako
 * {@see CarriesCustomerWords}); kdo ji nemá, volbu nevykládá. Jádro se podle druhu ani podle volby nevětví, jen se ptá.
 */
interface ExplainsChoice
{
    /**
     * Co řemeslník volbou v odpovědi `$answer` na kartu s obsahem `$payload` rozhodl a co ne, jako fakt pro Báru;
     * `null`, když odpověď volba není (jeho vlastní slova) nebo ji karta nevykládá.
     *
     * @param  array<string, mixed>  $payload  uložený obsah
     * @param  array<string, mixed>  $answer  uložená odpověď
     */
    public function choiceMeaning(array $payload, array $answer): ?string;
}

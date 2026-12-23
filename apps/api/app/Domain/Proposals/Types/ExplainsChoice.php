<?php

namespace App\Domain\Proposals\Types;

/**
 * Karta, jejíž volba sama neříká, co znamená a co se jí stalo (#1522, živá zkouška #2218: holou hodnotu volby Bára
 * četla po svém). Volba proto do složky nejde jako holá hodnota, ale jako fakt, co jí řemeslník rozhodl a co se tím
 * provedlo: u otázky na platbu třeba, že schválená připomínka odejde sama. Schopnost má druh návrhu, který ji předá obsahu karty, i obsah sám (stejně jako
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
     * @param  array<string, mixed>|null  $done  data výsledku příkazu, kterým se odpověď provedla; `null`, když příkaz neměla nebo výsledek ještě není
     */
    public function choiceMeaning(array $payload, array $answer, ?array $done): ?string;
}

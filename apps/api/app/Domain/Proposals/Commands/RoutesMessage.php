<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\Route\MessageRoute;

/**
 * Odložený příkaz se zprávou zákazníkovi, který umí říct, kudy by zpráva odešla teď (#788, rozhodnutí zakladatele
 * 20. 12. 2026: „Jak by odešla teď“): karta ukáže kanál a adresu podle aktuálního stavu, při schválení se spočítá znovu
 * a výjimečně může být jiná. Rozhodne tím samým pravidlem jako odeslání ({@see MessageRoute}), nic se neukládá.
 * Karta se podle příkazu nevětví, zeptá se modulu.
 */
interface RoutesMessage extends DeferredCommand
{
    /**
     * Kudy by zpráva odešla, kdyby ji řemeslník schválil teď; `null`, když by teď neodešla (není kontakt, kanál nedoručuje,
     * schválení by ji odmítlo stejnou kontrolou jako při provedení). Čte ve firmě návrhu z kontextu volajícího.
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     */
    public function route(array $input, Proposal $proposal): ?MessageRoute;
}

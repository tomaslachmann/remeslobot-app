<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Actions\Action;
use App\Domain\Proposals\Allowances\CardAllowances;

/**
 * Odložený příkaz (nebo jeho obsah), jehož karta nabízí „příště se neptat“ (#488), ačkoli ji dohoda sama neschválí
 * ({@see GrantedByAgreement}; ten oblast říká svými akcemi). Příkaz sám řekne oblast samostatnosti, ve které by se Bára
 * s dohodou příště neptala; příkaz bez obou rozhraní volbu nemá ({@see CardAllowances}).
 */
interface OffersAutonomy
{
    /**
     * Oblast, u zprávy i téma, které u ní Bára označila („zeptej se“ v tématu zprávu drží dál), a akce, kterou příkaz provede:
     * z ní se bere zákazník. Bez akce úkon míří na zákazníka karty. `null` = karta volbu nemá.
     *
     * @param  array<string, mixed>  $input
     * @return array{area: string, topic: string|null, action: Action|null}|null
     */
    public function offeredAutonomy(array $input): ?array;
}

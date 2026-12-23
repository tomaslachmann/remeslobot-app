<?php

namespace App\Domain\Proposals\Commands;

/**
 * Karta, která nese upozornění: co provedení nebrání, ale řemeslník to má vědět (u faktury třeba chybějící zápis
 * v rejstříku). Na kartě je vidí sám; když kartu vyřídí dohoda, řekne mu je Bára s výsledkem (zakladatel 23. 12. 2026:
 * „Vystaví sama a upozornění řekne (Doporučeno)“). Schopnost má příkaz, který je nese ve vstupu, a druh návrhu
 * schválení, který je předá ze svého příkazu.
 */
interface CarriesWarnings
{
    /**
     * Upozornění ve vstupu příkazu (u druhu návrhu v obsahu karty), jak je karta ukazuje: `code` a `reason`; prázdné,
     * když žádné nenese.
     *
     * @param  array<string, mixed>  $input  uložený vstup příkazu nebo obsah karty
     * @return list<array<array-key, mixed>>
     */
    public function warnings(array $input): array;
}

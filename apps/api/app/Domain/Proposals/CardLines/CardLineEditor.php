<?php

namespace App\Domain\Proposals\CardLines;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposal;
use App\Support\Registry\Named;

/**
 * Úprava položek „konceptu s položkami“ přímo z čekající karty (#1490; zakladatel 25. 11. 2026: „Větou i přímo na
 * kartě“). Jméno modulu je typ odloženého příkazu karty, nad jejímž konceptem úprava běží (koncept faktury z karty
 * `issue_invoice`, nabídka z karty `send_quote` #1536). Jádro modul jen najde podle typu příkazu karty ({@see CardLineEditors}),
 * podle druhu se nevětví.
 *
 * Modul zapíše položky tutéž akcí, jakou je zapisuje Bára (žádná druhá cesta zápisu ani druhé ověřování), a čekající
 * kartu nahradí novou nad novou verzí konceptu: starý souhlas propadne.
 */
interface CardLineEditor extends Named
{
    /**
     * Zapíše položky `$lines` do konceptu čekající karty `$card` v očekávané verzi `$expectedVersion` za řemeslníka
     * `$tradesman` a kartu nahradí. Neúspěch zápisu (zastaralá verze, odmítnutí akce) vrátí ve výsledku; co selže
     * po zápisu (karta mezitím vyřízená), vyhodí a zápis vrátí: zápis a nahrazení karty jsou jedna transakce.
     *
     * @param  list<array{name: string, quantity: string, unit: string, unit_price: int, vat_code: string|null}>  $lines
     *
     * @throws Rejection
     */
    public function revise(Actor $tradesman, Proposal $card, int $expectedVersion, array $lines, string $idempotencyKey): RevisedCard;
}

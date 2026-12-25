<?php

namespace App\Domain\Proposals\Types;

/**
 * Karta, jejíž uložený obsah nese částky a procenta v nejmenších jednotkách (haléře, setiny procenta): model by je četl
 * jako koruny (živá zkouška PR #2361: „762 300 Kč“ místo 7 623 Kč), proto obsah pro něj skládá sama. Schopnost má druh
 * návrhu, který ji předá obsahu karty nebo příkazu schválení, i obsah a příkaz sám (u příkazu je obsahem jeho vstup); kdo ji
 * nemá, jde modelu, jak je uložený.
 */
interface PayloadForModel
{
    /**
     * Obsah karty, jak ho dostane model: částky a procenta ve tvaru k vyslovení, ID a podmínky beze změny.
     *
     * @param  array<string, mixed>  $payload  uložený obsah
     * @return array<string, mixed>
     */
    public function payloadForModel(array $payload): array;
}

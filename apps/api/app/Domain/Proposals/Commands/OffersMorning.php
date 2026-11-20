<?php

namespace App\Domain\Proposals\Commands;

use Carbon\CarbonImmutable;

/**
 * Odložený příkaz, jehož schválení v noci nabídne vedle „Poslat“ i „Ráno v …“ (#465, rozhodnutí
 * zakladatele 9. 11. 2026: „Ano, nabídnout i u karet“): zpráva zákazníkovi pak počká na začátek okna
 * zpráv firmy a do té doby jde vrátit, stejně jako u „Píšu sám“. Schválení se podle příkazu
 * nevětví, zeptá se modulu; volbu nese odpověď řemeslníka v poli {@see self::ANSWER}
 * (`{"decision": "approve", "morning": true}`) a příkaz ji čte z {@see ApprovedCommand::$answer}.
 */
interface OffersMorning extends DeferredCommand
{
    /** Pole odpovědi s volbou „Ráno v …“. */
    public const string ANSWER = 'morning';

    /**
     * Kdy by schválená zpráva s volbou „Ráno v …“ teď odešla; `null` = volba se nenabízí (přes den,
     * firma okno zpráv vypnula, nebo zprávu drží tiché hodiny i bez volby). Firma je z aktivního kontextu.
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     */
    public function morning(array $input, string $proposalId): ?CarbonImmutable;
}

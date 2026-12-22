<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Proposal;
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
     * firma okno zpráv vypnula, zprávu drží tiché hodiny i bez volby, nebo ráno už neplatí). Firma je firma návrhu.
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     */
    public function morning(array $input, Proposal $proposal): ?CarbonImmutable;

    /**
     * Odmítne volbu „Ráno v …“, když by zpráva nikdy neodešla (firma okno zpráv vypnula, nebo ráno už neplatí),
     * hned při odpovědi, jako „Píšu sám“.
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     *
     * @throws Rejection `initiation_closed`, nebo `invalid_answer` u zprávy, která ráno už neplatí
     */
    public function ensureMorningPossible(array $input, Proposal $proposal): void;

    /**
     * Do kdy schválená zpráva s volbou „Ráno v …“ ještě čeká na okno zpráv (`held_until`); `null`, když už
     * odešla, se vrátila nebo nečeká. Fakt pro slova rozhodnutí, ať Bára neřekne, že zpráva odešla.
     *
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     */
    public function waitingUntil(array $input, Proposal $proposal): ?CarbonImmutable;
}

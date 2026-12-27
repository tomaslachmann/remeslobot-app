<?php

namespace App\Domain\Proposals;

use App\Domain\Rooms\InitiatedBy;

/**
 * Port: jaký původ odchozí zprávy ({@see InitiatedBy}) smí nést návrh, který založil tah parťáka,
 * jestli ho založil tah rozhovoru se zákazníkem nebo myslící tah, v čím rozhovoru s řemeslníkem vznikl a nad kterou zakázkou.
 * Návrh si původ v obsahu jen tvrdí; kolik smí, určí kód podle toho, odkud návrh přišel (režim
 * tahu `proposals.turn_id`), ne data od parťáka. Implementuje ho modul Assistant, ať Proposals
 * nezávisí na tazích.
 *
 * Rozhodnutí zakladatele 3. 11. 2026 (review #186): „Kód podle vzniku“; parťák původ nastavit
 * nemůže, takže neobejde zeď 22–06, tiché hodiny ani strop zahajovaných zpráv.
 */
interface TurnOrigins
{
    /** Nejvolnější původ pro návrhy tahu `$turnId`; `null` = tah neznámý (návrh bez tahu). */
    public function allowed(string $turnId): ?InitiatedBy;

    /**
     * Je `$turnId` tah rozhovoru se zákazníkem (režim `customer`)? Neznámý tah ne. Podnět po předání
     * vzniká jen z tohoto režimu (#522).
     */
    public function fromCustomer(string $turnId): bool;

    /**
     * @param  list<string>  $turnIds
     * @return list<string> ID tahů se zákazníkem malými písmeny, bez neznámých a cizích tahů
     */
    public function customersAmong(array $turnIds): array;

    /**
     * Je `$turnId` myslící tah (Hlídač, ADR 0044)? Neznámý tah ne. Odpověď na otázku jen z takového tahu
     * založí podnět (#1178): otázka z rozhovoru už navazující tah budí sama.
     */
    public function fromThinking(string $turnId): bool;

    /**
     * Které z tahů `$turnIds` jsou myslící ({@see self::fromThinking()}), jedním dotazem: složka Hlídače takhle
     * označí všechny své karty najednou (#1171). Neznámé tahy ne.
     *
     * @param  list<string>  $turnIds
     * @return list<string> ID myslících tahů malými písmeny
     */
    public function thinkingAmong(array $turnIds): array;

    /**
     * Řemeslník, s nímž parťák mluvil v tahu `$turnId` (režim `tradesman`, #761); jiný nebo neznámý
     * tah `null`. Členství neověřuje, to udělá až zápis do rozhovoru.
     */
    public function conversationOwner(string $turnId): ?string;

    /** Zakázka, nad kterou myšlení v tahu `$turnId` běželo (#137); jiný nebo neznámý tah `null`. */
    public function jobOf(string $turnId): ?string;

    /**
     * Patří karta z tahu `$turnId` po vyřízení do rozhovoru toho, kdo ji vyřídil (#802)? Neznámý tah ne.
     */
    public function outcomeGoesToDecider(string $turnId): bool;
}

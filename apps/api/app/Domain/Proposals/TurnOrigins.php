<?php

namespace App\Domain\Proposals;

use App\Domain\Rooms\InitiatedBy;

/**
 * Port: jaký původ odchozí zprávy ({@see InitiatedBy}) smí nést návrh, který založil tah parťáka.
 * Návrh si původ v obsahu jen tvrdí; kolik smí, určí kód podle toho, odkud návrh přišel (režim
 * tahu `proposals.turn_id`), ne data od parťáka. Implementuje ho modul Assistant, ať Proposals
 * nezávisí na tazích.
 *
 * Moje rozhodnutí (manažer): hranice nesmí jít obejít daty od parťáka (zeď 22–06, tiché hodiny
 * ani strop zahajovaných zpráv). Zakladatel se ještě vyjádří (review #186, otázka 3).
 */
interface TurnOrigins
{
    /** Nejvolnější původ pro návrhy tahu `$turnId`; `null` = tah neznámý (návrh bez tahu). */
    public function allowed(string $turnId): ?InitiatedBy;
}

<?php

namespace App\Domain\Proposals;

use App\Domain\Rooms\InitiatedBy;

/**
 * Port: jaký původ odchozí zprávy ({@see InitiatedBy}) smí nést návrh, který založil tah parťáka,
 * a jestli ho založil tah rozhovoru se zákazníkem.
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
}

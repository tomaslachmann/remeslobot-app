<?php

namespace App\Domain\Proposals\Commands;

use App\Domain\Proposals\Proposal;
use App\Domain\Rules\RuleInEffect;

/**
 * Odložený příkaz, jehož schválení pustí úkon proti zákazům, které karta řekla (ADR 0051: jednorázová výjimka). Zákaz, který
 * přibyl až po vzniku karty, karta řekne živě a souhlas ho musí jmenovat; jinak se zeptá znovu.
 */
interface ReleasesBans extends DeferredCommand
{
    /** Pole souhlasu s ID verzí dohod, které karta řekla navíc. */
    public const string RELEASES = 'releases';

    /**
     * @param  array<string, mixed>  $input  vstup uloženého návrhu
     * @return list<RuleInEffect>
     */
    public function unseenBans(array $input, Proposal $proposal): array;
}

<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Rules\Book\RuleBook;

/**
 * Druh, jehož dohoda může držet i to, co by jinak pustila dohoda téhož druhu v jiné oblasti (samostatnost: „u peněz se
 * nejdřív zeptej“ drží i zprávy o penězích vlastními slovy, #1617). Až taková dohoda skončí, začne o tom rozhodovat dohoda
 * držené oblasti, takže ji karta ukončení musí říct ({@see RuleBook::after()}).
 */
interface HoldsBackAgreements extends RuleKind
{
    /**
     * Oblast, jejíž dohody dohoda s parametry `$params` drží, ať mluví o kterékoli oblasti; `null`, když nic nedrží.
     *
     * @param  array<mixed>  $params
     */
    public function heldTopic(array $params): ?string;
}

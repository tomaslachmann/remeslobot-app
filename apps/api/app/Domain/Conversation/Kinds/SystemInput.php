<?php

namespace App\Domain\Conversation\Kinds;

/**
 * Druh záznamu od systému, který smí být vstupem tahu, i když ho řemeslník nenapsal (ADR 0049, zásada 4): výsledek
 * vyřízené karty. Záznam odkazuje na kartu (`proposal_id`) a fakta vstupu tah čte z ní; jiný vstup od systému tohle
 * rozhraní nemá. Vstupem je jen záznam, který to má v obsahu výslovně ({@see self::STARTS_TURN}); kdy, rozhoduje ten,
 * kdo záznam píše. Za jeho slova takový záznam neplatí (zásada 5): tvrzení ani nástroje, které hledají jeho slova,
 * berou jen druhy, které píše řemeslník.
 *
 * TODO(#1819): další druhy vstupu od systému (K5, události mimo rozhovor) kontrakt rozšíří; dnes ho tah čte jako kartu.
 */
interface SystemInput extends EntryKind
{
    /** Pole obsahu záznamu: `true` = záznam je vstupem tahu a tah spustí. */
    public const string STARTS_TURN = 'starts_turn';
}

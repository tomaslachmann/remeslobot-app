<?php

namespace App\Domain\Assistant\Tools\CardInResult;

use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\TurnTool;

/**
 * Nástroj, jehož kartu zakládá brána ({@see ProposeDecision}, karta z `defer()`) a jehož výsledek pro model nese text
 * karty (#1685): karta ukazuje údaj složený kódem (částku, doklad, datum), podle kterého řemeslník pozná, že model
 * vybral jiný záznam, než myslel. Bára ho pak zopakuje z karty, ne ze slova řemeslníka. Platí i pro obnovený tah,
 * kdy brána kartu znovu neskládá, proto schopnost nástroje, ne vlastnost odloženého příkazu.
 *
 * Jen pro nástroje, jejichž kartu zakládá brána. Nástroj, který kartu zakládá sám kostrou `CommandCards` (`defer()`
 * vrací `null`), to říká parametrem `cardInResult`: kostra je závislost nástrojů v registru a čtení rozhraní přes
 * `TurnTools` by z ní udělalo kruh. Že se cesty nepletou a že rozhraní nemá nástroj strany zákazníka (text karty patří
 * řemeslníkovi), hlídá `CardInResultToolsTest`.
 */
interface ShowsCardInResult extends TurnTool {}

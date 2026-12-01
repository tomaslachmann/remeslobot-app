<?php

namespace App\Domain\Assistant\Tools\CardInResult;

use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\TurnTool;

/**
 * Nástroj, jehož kartu zakládá brána ({@see ProposeDecision}, karta z `defer()`) a jehož výsledek pro model nese text
 * karty (#1685): karta ukazuje údaj složený kódem (částku, doklad, datum), podle kterého řemeslník pozná, že model
 * vybral jiný záznam, než myslel. Bára ho pak zopakuje z karty, ne ze slova řemeslníka. Platí i pro obnovený tah,
 * kdy brána kartu znovu neskládá, proto schopnost nástroje, ne vlastnost odloženého příkazu. Nástroj, který zakládá
 * kartu sám kostrou `CommandCards`, to říká parametrem `cardInResult`.
 */
interface ShowsCardInResult extends TurnTool {}

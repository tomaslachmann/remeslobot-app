<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\TurnCardCap;

/**
 * Druh návrhu, který čeká na rozhodnutí řemeslníka (otázka, schválení): karta do denního stropu karet z myšlení
 * ({@see TurnCardCap}, #248). Oznámení ji nemá, jen informuje. Strop se ptá na tohle rozhraní, ne na název druhu.
 */
interface DecisionCardType extends ProposalType {}

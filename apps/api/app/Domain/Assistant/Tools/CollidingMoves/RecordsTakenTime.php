<?php

namespace App\Domain\Assistant\Tools\CollidingMoves;

use App\Domain\Assistant\Tools\TurnTool;

/**
 * Nástroj, kterým tah zapisuje čas, kdy řemeslník nemůže, a s ním návrh přesunu dotčených termínů ({@see CollidingMoves}).
 * Když model v jedné odpovědi zavolá takových víc („ve středu a ve čtvrtek mám obsazeno“), o přesunech rozhodne až
 * poslední z nich ({@see MovesByAgreement::held()}): jinak by zákazníkovi odešel čas, který další zápis hned zabere.
 */
interface RecordsTakenTime extends TurnTool {}

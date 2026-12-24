<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\Tools\CollidingMoves\MovesByAgreement;

/**
 * Nástroj, kterým tah na pokyn řemeslníka zapisuje, nabízí, přesouvá nebo ruší termín zákazníka. Jediná definice
 * „nástroje termínů“ pro pojistku přesunů z nepřítomnosti ({@see MovesByAgreement}, #1611): když tah takový nástroj
 * zavolal, řemeslník o některém termínu něco řekl sám a přesun ostatních podle dohody neodejde. Nový nástroj termínů
 * rozhraní dostane, jinak ho pojistka nevidí (hlídá `CollidingMovesGuardTest`).
 */
interface ChangesAppointments extends TurnTool {}

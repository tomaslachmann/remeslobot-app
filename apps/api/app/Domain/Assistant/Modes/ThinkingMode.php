<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Assistant\Context\Dossier\Dossier;

/**
 * Režim myslícího tahu (CONTEXT: Myslící tah; ADR 0044): jen takový režim dostane složku subjektu
 * ({@see Dossier}). Zákaznický tah ani jiný režim, který píše zákazníkovi, ji nemá, ať je místnost
 * člověka, nebo anonymní (schválená tabulka testů #225: „v režimu zákazníka složka není“).
 */
interface ThinkingMode extends TurnMode {}

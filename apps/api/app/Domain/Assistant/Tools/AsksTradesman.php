<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Proposals\Actions\RaiseProposal;

/**
 * Nástroj třídy „otázka řemeslníkovi“ (návrh §1.4): jediné, co volání udělá, je otázka, na kterou
 * parťák čeká odpověď (`ask_tradesman`). Třídu říká nástroj sám, ne typ výstupu: návrh
 * ({@see RaiseProposal}) zakládá i zápis bez dopadu ven (`note_from_customer`, G3), který otázkou
 * v tomhle smyslu není (review #379 L3). Architektonický test drží, že takový nástroj má typ
 * rizika `RaiseProposal`.
 */
interface AsksTradesman extends TurnTool {}

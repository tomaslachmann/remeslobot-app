<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Proposals\Actions\RaiseProposal;

/**
 * Značka nástroje třídy „otázka řemeslníkovi“ (návrh §1.4): jediné, co volání udělá, je otázka,
 * na kterou parťák čeká odpověď (`ask_tradesman`, `ask_for_decision`). Třídu říká nástroj sám, ne typ výstupu: návrh
 * ({@see RaiseProposal}) zakládá i zápis bez dopadu ven (`relay_customer_note`, G3), který otázkou
 * v tomhle smyslu není (review #379 L3). Test katalogu nástrojů (`ToolCatalogTest`) drží, že
 * nástroj se značkou má typ rizika `RaiseProposal` a že značka s jiným typem třídu otázky nedá.
 */
interface TradesmanQuestionTool extends OwnWording {}

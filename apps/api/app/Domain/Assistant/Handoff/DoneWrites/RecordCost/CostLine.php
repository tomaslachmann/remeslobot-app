<?php

namespace App\Domain\Assistant\Handoff\DoneWrites\RecordCost;

use App\Domain\Costs\Cost;
use App\Domain\Costs\Text\CostText;

/** Náklad jedním výrazem pro věty na kartě předání: „2 000 Kč (cesta k Novákovi)“; jen to, co je v nákladu uložené. */
final class CostLine
{
    /** Výraz pro náklad `$id` (i zrušený), nebo `null`, když takový není. */
    public static function of(mixed $id): ?string
    {
        $cost = is_string($id) ? Cost::query()->find($id) : null;
        if ($cost === null) {
            return null;
        }
        $description = CostText::description($cost);
        $amount = CostText::amount($cost->total, $cost->currency) ?? '';

        return trim($amount.($description === null ? '' : " ({$description})")) ?: '(bez údajů)';
    }
}

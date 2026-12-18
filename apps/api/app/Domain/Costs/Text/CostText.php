<?php

namespace App\Domain\Costs\Text;

use App\Domain\Costs\Cost;
use App\Domain\Documents\Totals\SpokenAmount;

/**
 * Jediné místo, které z nákladu skládá slova pro člověka: částku, popis a zakázku (nebo „režie“).
 * Karta předání, seznam záznamů i řádek deníku z nich jen skládají své věty.
 */
final class CostText
{
    /** Jak se jmenuje náklad bez zakázky. */
    public const OVERHEAD = 'režie';

    /** Částka čtená člověkem („2 000 Kč“), nebo `null`, když chybí částka nebo měna. */
    public static function amount(?int $total, ?string $currency): ?string
    {
        return $total === null || $currency === null ? null : SpokenAmount::of($total, $currency);
    }

    /** Popis nákladu bez okrajových mezer, nebo `null`, když žádný není. */
    public static function description(Cost $cost): ?string
    {
        $description = $cost->description === null ? '' : trim($cost->description);

        return $description === '' ? null : $description;
    }

    /** Název zakázky nákladu, bez zakázky „režie“ (čte `job`, načtěte ho předem). */
    public static function allocation(Cost $cost): string
    {
        return $cost->job->title ?? self::OVERHEAD;
    }

    /**
     * Výčet pro krok deníku: částka kroku (tehdy platná), popis, zakázka nebo režie; co chybí, se vynechá.
     * Nejasná zakázka účtenky není režie, tak se nevypíše vůbec.
     */
    public static function stepLine(Cost $cost, ?int $total, ?string $currency): string
    {
        $allocation = $cost->job === null && in_array('job', $cost->unclear_fields, true) ? null : self::allocation($cost);

        return implode(', ', array_filter([self::amount($total, $currency), self::description($cost), $allocation], fn (?string $part): bool => $part !== null));
    }
}

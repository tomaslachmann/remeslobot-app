<?php

namespace App\Domain\Drawer\Sections\StepLog;

/**
 * Stránka deníku (přihrádka Co udělala Bára, návrh 11h): kroky od nejnovějšího, počet všech kroků
 * výběru (ne jen na stránce), kurzor další stránky, což je krok, před kterým výpis pokračuje
 * (`null` = poslední stránka), a počet kroků výběru za celý den u každého dne firmy na stránce
 * (datum => počet, od nejnovějšího).
 */
final readonly class StepLogPage
{
    /**
     * @param  list<StepLogEntry>  $items
     * @param  array<string, int>  $days
     */
    public function __construct(public array $items, public int $count, public ?string $nextCursor, public array $days) {}
}

<?php

namespace App\Domain\Drawer\Sections\StepLog;

/**
 * Stránka deníku (přihrádka Co udělala Bára, návrh 11h): kroky od nejnovějšího, počet všech kroků
 * výběru (ne jen na stránce) a kurzor další stránky, což je krok, před kterým výpis pokračuje
 * (`null` = poslední stránka).
 */
final readonly class StepLogPage
{
    /** @param  list<StepLogEntry>  $items */
    public function __construct(public array $items, public int $count, public ?string $nextCursor) {}
}

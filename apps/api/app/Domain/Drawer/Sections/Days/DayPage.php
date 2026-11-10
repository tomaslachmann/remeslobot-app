<?php

namespace App\Domain\Drawer\Sections\Days;

use App\Domain\Conversation\Days\FoldedDay;

/**
 * Stránka výpisu dnů (přihrádka Dny, návrh 11e): dny s věcmi od nejnovějšího, počet všech takových
 * dnů (ne jen na stránce) a kurzor další stránky, což je den, před kterým výpis pokračuje (`null` = poslední stránka).
 */
final readonly class DayPage
{
    /** @param  list<FoldedDay>  $items */
    public function __construct(public array $items, public int $count, public ?string $nextCursor) {}
}

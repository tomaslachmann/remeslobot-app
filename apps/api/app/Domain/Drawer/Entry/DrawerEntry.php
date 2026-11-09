<?php

namespace App\Domain\Drawer\Entry;

use App\Domain\Conversation\Days\FoldedDay;
use App\Domain\Drawer\Sections\Section;
use App\Support\Time\LocalDate;

/**
 * Vstup do šuplíku (vize 5.7, návrh 10a a 10b): dnešek firmy, poslední dny od nejnovějšího,
 * každý složený do jednoho řádku, a přihrádky v pevném pořadí.
 */
final readonly class DrawerEntry
{
    /**
     * @param  list<FoldedDay>  $recentDays
     * @param  list<Section>  $sections
     */
    public function __construct(
        public LocalDate $today,
        public array $recentDays,
        public array $sections,
    ) {}
}

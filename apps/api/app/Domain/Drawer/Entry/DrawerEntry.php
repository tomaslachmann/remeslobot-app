<?php

namespace App\Domain\Drawer\Entry;

use App\Domain\Conversation\Days\FoldedDay;
use App\Support\Time\LocalDate;

/**
 * Vstup do šuplíku (vize 5.7, návrh 10a a 10b): dnešek firmy, poslední dny od nejnovějšího,
 * každý jedním řádkem ({@see FoldedDay}), a přihrádky v pevném pořadí, každá se svým údajem na
 * dlaždici ({@see SectionTile}).
 */
final readonly class DrawerEntry
{
    /**
     * @param  list<FoldedDay>  $recentDays
     * @param  list<SectionTile>  $sections
     */
    public function __construct(
        public LocalDate $today,
        public array $recentDays,
        public array $sections,
    ) {}
}

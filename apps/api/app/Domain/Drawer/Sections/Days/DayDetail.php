<?php

namespace App\Domain\Drawer\Sections\Days;

use App\Domain\Conversation\Days\FoldedDay;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Steps\AssistantStep;

/**
 * Detail dne (návrh 25a): řádek dne, zastávky řemeslníka (návštěvy, které ten den zasáhly) a kroky
 * parťáka z deníku, obojí od nejstaršího. Zastávky a kroky jsou dva seznamy, ať je aplikace odliší;
 * do osy je skládá podle času.
 */
final readonly class DayDetail
{
    /**
     * @param  list<RecordRow>  $stops
     * @param  list<AssistantStep>  $steps
     */
    public function __construct(public FoldedDay $day, public array $stops, public array $steps) {}
}

<?php

namespace App\Domain\Memories\Recall\Subjects;

use App\Domain\Memories\HeldMemories;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemoryAudience;
use App\Support\Registry\Named;
use Illuminate\Database\Eloquent\Builder;

/**
 * Jak se Báře vybavuje paměť jednoho subjektu (návrh vybavování v #285): modul v podsložce
 * `Recall/Subjects/<Subjekt>`, jméno je hodnota `MemorySubject`. Vybavování se podle subjektu
 * nevětví; nový subjekt paměti je nový modul a registrace.
 *
 * TODO(#902): co se vybaví, když se rozhovor dotkne člověka nebo zakázky (`touchedBy()`).
 */
interface RecallSubject extends Named
{
    /**
     * Co z paměti subjektu má Bára před posluchačem v hlavě pořád, od začátku rozhovoru; `null`,
     * když u tohoto subjektu nic takového není. Dostane paměť, kterou Bára drží a posluchač ji
     * smí slyšet ({@see HeldMemories}), a jen ji zúží: hranici posluchače rozšířit nemůže.
     *
     * @param  Builder<Memory>  $held
     * @return Builder<Memory>|null
     */
    public function standing(Builder $held, MemoryAudience $audience): ?Builder;
}

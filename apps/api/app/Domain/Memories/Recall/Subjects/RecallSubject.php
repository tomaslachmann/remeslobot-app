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

    /**
     * Co se Báře vybaví, když v rozhovoru přijde řeč na tento subjekt s ID `$id` (člověk i se
     * svými otevřenými zakázkami, zakázka i se svým zákazníkem); `null`, když se u subjektu při
     * dotyku nic nevybavuje. Stejně jako {@see standing()} jen zúží, co posluchač smí slyšet.
     *
     * @param  Builder<Memory>  $held
     * @return Builder<Memory>|null
     */
    public function touchedBy(Builder $held, string $id): ?Builder;

    /**
     * O kom nebo o čem paměť tohoto subjektu je, jak to pozná člověk (jméno člověka, název
     * zakázky); `null`, když subjekt jméno nemá (řemeslník, se kterým Bára mluví; paměť bez vazby).
     */
    public function named(Memory $memory): ?string;

    /**
     * ID člověka nebo zakázky, o kterých paměť tohoto subjektu je; `null`, když subjekt v záznamech
     * nemá adresu (řemeslník, se kterým Bára mluví; paměť bez vazby).
     */
    public function subjectId(Memory $memory): ?string;

    /**
     * Vazby paměti, ze kterých {@see self::named()} jméno skládá: kdo jmenuje víc pamětí naráz, načte
     * je předem jedním dotazem.
     *
     * @return list<string>
     */
    public function namedFrom(): array;
}

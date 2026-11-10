<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Memories\Recall\Recalled;
use App\Domain\Memories\Recall\Recollection;

/**
 * Co si Bára v tahu vybaví ze své paměti (CONTEXT: Paměť; návrh vybavování v #285). Před kým
 * mluví, a tedy co si smí vybavit, říká režim tahu; odkud paměť je, ví implementace. Další zdroj
 * (dokumenty, katalog) je druhá implementace za tímto rozhraním.
 */
interface MemoryRecall
{
    /**
     * Co má Bára v hlavě pořád, od začátku tahu: od nejnovějšího a kolik dalších se nevešlo.
     * Čte ve firmě z `CompanyContext::run()` volajícího.
     */
    public function standing(AssistantTurn $turn): Recollection;

    /**
     * Z dotčených záznamů ty, o kterých Bára něco vědět může (člověk, zakázka), každý jednou;
     * ostatních (návštěva, paměť sama) se vybavování netýká.
     *
     * @return list<RecordAddress>
     */
    public function subjects(RecordAddress ...$touched): array;

    /**
     * Z dotčených záznamů ID pamětí, které výsledek nese sám: Bára je má před sebou, k lidem
     * a zakázkám z téhož výsledku se jí znovu nevybaví.
     *
     * @return list<string>
     */
    public function alreadyRead(RecordAddress ...$touched): array;

    /**
     * Co se Báře vybaví, když tah přijde na `$subjects`: od nejnovějšího a kolik dalších se
     * nevešlo. Co si v tahu už vybavila (`$except`, ID pamětí), se jí nevybaví podruhé.
     * Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * @param  list<RecordAddress>  $subjects
     * @param  list<string>  $except
     */
    public function about(AssistantTurn $turn, array $subjects, array $except): Recollection;

    /**
     * Z toho, co se Báře v tahu už vybavilo (`$ids`), to, co pořád drží: obnovený tah nevybírá
     * znovu, jen zopakuje totéž, a co mezitím zapomněla, už neřekne. Čte ve firmě
     * z `CompanyContext::run()` volajícího.
     *
     * @param  list<string>  $ids
     * @return list<Recalled>
     */
    public function stillHeld(AssistantTurn $turn, array $ids): array;
}

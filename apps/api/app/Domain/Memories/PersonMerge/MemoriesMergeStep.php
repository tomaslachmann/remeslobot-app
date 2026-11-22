<?php

namespace App\Domain\Memories\PersonMerge;

use App\Domain\Actions\ActionContext;
use App\Domain\Memories\Memory;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Person;

/**
 * Krok sloučení lidí pro paměť (#1111): paměť o sloučeném člověku (i zapomenutá a starší znění)
 * patří výslednému. Text se nemění a nic se neslučuje; co si odporuje, posoudí model.
 */
final readonly class MemoriesMergeStep implements MergeStep
{
    public function name(): string
    {
        return 'memories';
    }

    public function merge(ActionContext $context, Person $from, Person $into): void
    {
        Memory::query()->where('person_id', $from->id)->update(['person_id' => $into->id]);
    }
}

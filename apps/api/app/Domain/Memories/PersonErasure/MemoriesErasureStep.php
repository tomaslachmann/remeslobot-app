<?php

namespace App\Domain\Memories\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Jobs\Job;
use App\Domain\Memories\Actions\ForgetMemory;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemorySubject;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Builder;

/**
 * Krok výmazu člověka pro paměť (#296, ADR 0040): paměť o člověku a o jeho zakázkách se smaže celá, i zapomenutá a starší
 * znění. Slova napřed zapomene {@see ForgetMemory} stejně jako na „tohle zapomeň“: zmizí i ze vstupu příkazu, který
 * paměť zapsal, z místa, odkud ji Bára má, a ze starších znění, i když patřila k jinému subjektu. Oprava, která slova
 * převedla k někomu jinému, zůstane a jen se odpojí (`supersedes_id`).
 *
 * Zápis nové paměti drží člověka zamčeného ({@see MemorySubject::mustExist()}), u zakázky jejího zákazníka, takže během
 * výmazu žádná nepřibude. Paměti se zamykají od nejnovější jako v {@see ForgetMemory}, i s opravami, které se odpojí.
 */
final readonly class MemoriesErasureStep implements ErasureStep
{
    public function name(): string
    {
        return 'memories';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        /** @var list<string> $ids */
        $ids = Memory::query()->where(fn (Builder $about) => $about->whereIn('person_id', $personIds)
            ->orWhereIn('job_id', Job::query()->whereIn('customer_person_id', $personIds)->select('id')))
            ->orderByDesc('id')->pluck('id')->all();
        Memory::query()->where(fn (Builder $locked) => $locked->whereIn('id', $ids)->orWhereIn('supersedes_id', $ids))
            ->orderByDesc('id')->lockForUpdate()->get(['id']);

        foreach ($ids as $id) {
            // Vnitřek akce, ne `Actions::run`: zapomenutí je součást běžícího výmazu a jeho záznamu příkazu.
            (new ForgetMemory($id))->handle($context);
        }
        Memory::query()->whereIn('supersedes_id', $ids)->update(['supersedes_id' => null]);
        Memory::query()->whereIn('id', $ids)->delete();
    }
}

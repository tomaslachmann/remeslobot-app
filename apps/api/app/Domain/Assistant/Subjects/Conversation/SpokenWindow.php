<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\Aside;
use App\Domain\Conversation\Kinds\AsideGroup;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Výběr z rozhovoru pro model: řeč (věty řemeslníka a Báry) a záznamy stranou mezi ní, tedy kroky, karty a jejich
 * výsledky a úkony řemeslníka v aplikaci ({@see Aside}, #291, #1991, #2196). Jediné místo, kde se meze počítají: okno historie tahu i shrnutí rozhovoru
 * je počítají jen z řeči a záznamy stranou mají vlastní strop v každé skupině, takže dávka kroků ani karet řeč
 * nevytlačí ani z okna, ani ze shrnutí. Čte v rozhovoru uživatele z kontextu volajícího.
 */
final readonly class SpokenWindow
{
    public function __construct(private EntryKinds $kinds) {}

    /** Pořadí `$nth`-tého nejnovějšího záznamu řeči před `$before` (bez meze v celém rozhovoru), nebo `null`, když tolik řeči není. */
    public function nthLatest(int $nth, ?int $before = null): ?int
    {
        $seq = $this->spoken()->when($before !== null, fn (Builder $query) => $query->where('seq', '<', $before))
            ->orderByDesc('seq')->offset($nth - 1)->value('seq');

        return is_int($seq) ? $seq : null;
    }

    /** Je po `$after` aspoň `$count` záznamů řeči? */
    public function hasAfter(int $after, int $count): bool
    {
        return $this->spoken()->where('seq', '>', $after)->orderBy('seq')->offset($count - 1)->exists();
    }

    /**
     * Nejnovější řeč v rozsahu (`$after`, `$before`), nejvýš `$spoken` záznamů, a mezi ní nejvýš `$perGroup`
     * nejnovějších záznamů stranou z každé skupiny ({@see AsideGroup}, každá zvlášť),
     * vše od nejstaršího. Záznamy stranou sahají dolů k nejstarší vybrané řeči, a když se vešla všechna řeč rozsahu
     * (`complete`), až k `$after`. Nahoru sahají k `$before`, s `$trailing = false`
     * jen k poslední vybrané řeči (`lastSpoken`). Záznamy nad strop se jen spočítají
     * (`omittedSteps`, jen skupiny s {@see AsideGroup::countsOmitted()}).
     * TODO(#1819): `omitted_steps` nese i karty; přejmenovat a přeformulovat (mění `Tradesman/instructions.md`).
     */
    public function between(?int $after, int $before, int $spoken, int $perGroup, bool $trailing = true): SpokenSlice
    {
        $found = $this->spoken()->where('seq', '<', $before)->when($after !== null, fn (Builder $query) => $query->where('seq', '>', $after))
            ->orderByDesc('seq')->limit($spoken + 1)->get();
        $complete = $found->count() <= $spoken;
        $said = $found->take($spoken);
        $lastSpoken = $said->first()?->seq;
        $from = $complete ? $after : $said->last()?->seq;
        $upper = $trailing ? $before : $lastSpoken;
        $range = $upper === null ? null : $this->entries()->where('seq', '<', $upper)
            ->when($from !== null, fn (Builder $query) => $query->where('seq', '>', $from));
        $asides = [];
        $omitted = 0;
        foreach (AsideGroup::cases() as $group) {
            $inGroup = $range === null ? null : (clone $range)->whereIn('kind', $this->kinds->asidesOf($group));
            $taken = $inGroup === null ? [] : (clone $inGroup)->orderByDesc('seq')->limit($perGroup)->get()->all();
            $asides = [...$asides, ...$taken];
            $omitted += $inGroup === null || ! $group->countsOmitted() || count($taken) < $perGroup ? 0 : $inGroup->count() - count($taken);
        }

        return new SpokenSlice(array_values($said->concat($asides)->sortBy('seq')->values()->all()), $complete, $lastSpoken, $omitted);
    }

    /** @return Builder<ConversationEntry> */
    private function spoken(): Builder
    {
        return $this->entries()->whereNotIn('kind', $this->kinds->asides());
    }

    /** @return Builder<ConversationEntry> */
    private function entries(): Builder
    {
        return ConversationEntry::query()->where('user_id', UserContext::active());
    }
}

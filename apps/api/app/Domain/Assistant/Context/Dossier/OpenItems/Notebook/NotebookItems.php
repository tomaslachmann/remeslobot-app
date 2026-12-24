<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Notebook;

use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Company\Company;
use App\Domain\Notebook\NotebookEntry;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Otevřené záznamy Zápisníku ve složce (#1587, story #70 UC-4): co si řemeslník nechal zapsat a ještě neodškrtl, po
 * seznamech tak, jak je pojmenoval („Nákup“, „Půjčovna“…; zakladatel 18. 12. 2026: volné seznamy, žádné pevné druhy
 * „úkol“ a „nákup“). Řádek je jeden seznam se jménem, počtem otevřených a záznamy od nejstaršího ({@see NotebookEntry::described()}
 * a kdy byl zapsán). Je to fakt, ne pokyn: kdy a jestli věc připomenout (ráno, ve volné chvíli podle kalendáře), rozhoduje
 * Bára z kalendáře a složky, kód žádné pravidlo ani „volnou chvíli“ nemá. Hotový a zrušený záznam ve složce není. Ve složce
 * firmy (porada) všechny seznamy, ve složce zakázky jen záznamy k ní; člověk nic. Víc záznamů, než je `$limit`, složka nenese
 * (kolik jich je, říká `open_count`; zbytek přes `list_records` nad druhem `notebook`): každý seznam má řádek a podíl
 * z limitu, ať starý velký seznam ostatní nevytlačí. Seznam a stav se v záznamu neopakují (seznam je řádek, stav je vždy open).
 * TODO(#746): eval, že Bára věc z Zápisníku ráno zmíní a už připomenutou znovu nepřipomene.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class NotebookItems implements OpenItemSource
{
    public const string NAME = 'notebook_entries';

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        $open = NotebookEntry::query()->with('people')->where('state', NotebookEntry::OPEN);
        if (! isset($focus['company_wide'])) {
            if ($focus['job_id'] === null) {
                return [];
            }
            $open->where('job_id', $focus['job_id']);
        }
        // Klíč seznamu dává DB pro všechny záznamy stejně jako `NotebookEntry::inList` (jedna definice slévání).
        $entries = $open->selectRaw('notebook_entries.*, lower(list) as list_key')->orderBy('created_at')->orderBy('id')->get();
        /** @var Collection<string, Collection<int, NotebookEntry>> $groups */
        $groups = $entries->groupBy('list_key')->take($limit);
        $perList = max(1, intdiv($limit, max(1, $groups->count())));
        $timezone = Company::current()->timezone;

        $lists = [];
        foreach ($groups as $group) {
            $lists[] = [
                'list' => $group->firstOrFail()->list,
                'open_count' => $group->count(),
                'entries' => array_values($group->take($perList)->map(fn (NotebookEntry $entry): array => [
                    ...array_diff_key($entry->described(), ['list' => 1, 'state' => 1]),
                    'written_at' => IsoTimeRange::instantIn($entry->created_at, $timezone),
                ])->all()),
            ];
        }

        return $lists;
    }
}

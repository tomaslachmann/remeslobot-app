<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Notebook;

use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Company\Company;
use App\Domain\Notebook\NotebookEntry;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;

/**
 * Otevřené záznamy Zápisníku ve složce (#1587, story #70 UC-4): co si řemeslník nechal zapsat a ještě neodškrtl, po
 * seznamech tak, jak je pojmenoval („Nákup“, „Půjčovna“…; zakladatel 18. 12. 2026: volné seznamy, žádné pevné druhy
 * „úkol“ a „nákup“). Řádek je jeden seznam se jménem, počtem otevřených a záznamy od nejstaršího ({@see NotebookEntry::described()}
 * a kdy byl zapsán). Je to fakt, ne pokyn: kdy a jestli věc připomenout (ráno, ve volné chvíli podle kalendáře), rozhoduje
 * Bára z kalendáře a složky, kód žádné pravidlo ani „volnou chvíli“ nemá. Hotový a zrušený záznam ve složce není. Ve složce
 * firmy (porada) všechny seznamy, ve složce zakázky jen záznamy k ní; člověk nic. Víc záznamů, než je `$limit`, složka nenese
 * (kolik jich je, říká `open_count`; zbytek přes `list_records` nad druhem `notebook`).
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
        $open = NotebookEntry::query()->where('state', NotebookEntry::OPEN);
        if (! isset($focus['company_wide'])) {
            if ($focus['job_id'] === null) {
                return [];
            }
            $open->where('job_id', $focus['job_id']);
        }
        $counts = (clone $open)->selectRaw('lower(list) as list_key, count(*) as open_count')->groupBy('list_key')->pluck('open_count', 'list_key');
        $timezone = Company::current()->timezone;

        $lists = [];
        foreach ($open->orderBy('created_at')->orderBy('id')->limit($limit)->get() as $entry) {
            $key = mb_strtolower($entry->list);
            $lists[$key] ??= ['list' => $entry->list, 'open_count' => is_numeric($count = $counts[$key] ?? 0) ? (int) $count : 0, 'entries' => []];
            $lists[$key]['entries'][] = [...$entry->described(), 'written_at' => IsoTimeRange::instantIn($entry->created_at, $timezone)];
        }

        return array_values($lists);
    }
}

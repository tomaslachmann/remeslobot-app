<?php

namespace App\Domain\Assistant\ToolMemory;

use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Events\EventType;
use App\Domain\Events\EventTypes;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Platnost snímku v paměti nástrojů (#1717, varianta B; zakladatel 18. 12. 2026: „Hned po opravách A“): výsledek nástroje
 * je snímek záznamů, kterých se týká, a když se záznam potom změní jinou cestou (úprava položek na kartě, nahrazená karta,
 * přepsaný koncept, přijetí v portálu), snímek už neplatí. Čeho se týká, říká výsledek sám, bez větvení podle
 * nástroje nebo druhu záznamu: záznamy, kterých se dotkl ({@see ToolOutcome::$touched}), čekající karta, o které mluví
 * ({@see ToolOutcome::$waitingCardId}), a agregáty, které zapsala jeho akce ({@see ToolOutcome::$actionInvocationId}, příčina
 * událostí; tak i karta, kterou volání založilo).
 *
 * Verze záznamu je pořadí poslední události v logu (`domain_events.seq`), která se ho týká: událost samotného agregátu,
 * nebo událost jiného agregátu s typovanou vazbou na něj ({@see LinksAggregates}, dnes `job_id`: termín, nabídka, doklad
 * či platba na zakázce mění zakázku). Události, jejichž typ stav záznamu nemění ({@see LeavesRecordUnchanged}: PDF,
 * otevření v portálu, připomínka karty), se nepočítají.
 *
 * TODO(#1717): změny, které nesou události bez typované vazby na záznam, se nehlídají: platba a její storno u faktury
 * (vazba na doklad je jen v payloadu platby), náklady u zakázky (události nákladu vazbu na zakázku nemají) a akce, které
 * na agregátu událost nezapíšou.
 *
 * Čte ve firmě z `CompanyContext::run()` volajícího (RLS logu).
 */
final class SnapshotVersions
{
    /**
     * Čeho se výsledek `$outcome` týká a v jaké verzi: `{id agregátu: seq poslední události}`, agregát bez události má 0.
     * Výsledek bez agregátu vrátí prázdné pole, takový snímek se pak přehrává jako dřív.
     *
     * @return array<string, int>
     */
    public static function of(ToolOutcome $outcome): array
    {
        $ids = [...array_map(fn (RecordAddress $address): string => $address->id, $outcome->touched), $outcome->waitingCardId];
        if ($outcome->actionInvocationId !== null) {
            $ids = [...$ids, ...DB::table('domain_events')->where('causation_id', $outcome->actionInvocationId)->distinct()->pluck('aggregate_id')->all()];
        }
        $ids = array_values(array_unique(array_filter($ids, fn (mixed $id): bool => is_string($id))));
        $latest = self::latest($ids);

        return array_combine($ids, array_map(fn (string $id): int => $latest[$id] ?? 0, $ids));
    }

    /**
     * Záznamy paměti `$records`, jejichž některý agregát má od zápisu novější událost: `{id záznamu paměti: true}`.
     * Záznam bez `about` se nikdy nezastará.
     *
     * @param  list<ToolRecord>  $records
     * @return array<string, true>
     */
    public static function changed(array $records): array
    {
        $about = array_map(fn (ToolRecord $record): array => $record->about ?? [], $records);
        $latest = self::latest(array_values(array_unique(array_merge(...array_map(array_keys(...), $about)))));
        $changed = [];
        foreach ($records as $i => $record) {
            foreach ($about[$i] as $id => $seq) {
                if (($latest[$id] ?? 0) > $seq) {
                    $changed[$record->id] = true;
                }
            }
        }

        return $changed;
    }

    /**
     * Pořadí poslední události, která mění některý ze záznamů `$ids` (jeho vlastní, nebo s vazbou `job_id` na něj),
     * u záznamů, které v logu nějakou mají. Jeden dotaz nad indexy `(company_id, aggregate_id, seq)` a `(company_id, job_id, seq)`.
     *
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    private static function latest(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $company = CompanyContext::active();
        $unchanged = array_values(array_map(fn (EventType $type): string => $type->name(), array_filter(app(EventTypes::class)->all(), fn (EventType $type): bool => $type instanceof LeavesRecordUnchanged)));
        $latest = [];
        foreach (self::events('aggregate_id', $company, $ids, $unchanged)->unionAll(self::events('job_id', $company, $ids, $unchanged))->get() as $row) {
            if (is_string($row->record_id) && is_numeric($row->seq)) {
                $latest[$row->record_id] = max($latest[$row->record_id] ?? 0, (int) $row->seq);
            }
        }

        return $latest;
    }

    /**
     * Poslední událost (mimo typy `$unchanged`) každého ze záznamů `$ids` podle sloupce `$column`: vlastní agregát, nebo vazba.
     *
     * @param  'aggregate_id'|'job_id'  $column
     * @param  list<string>  $ids
     * @param  list<string>  $unchanged
     */
    private static function events(string $column, string $company, array $ids, array $unchanged): Builder
    {
        return DB::table('domain_events')->where('company_id', $company)->whereIn($column, $ids)->whereNotIn('type', $unchanged)
            ->groupBy($column)->selectRaw("{$column} as record_id, max(seq) as seq");
    }
}

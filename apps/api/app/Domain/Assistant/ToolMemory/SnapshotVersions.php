<?php

namespace App\Domain\Assistant\ToolMemory;

use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Events\EventType;
use App\Domain\Events\EventTypes;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Platnost snímku v paměti nástrojů (#1717, varianta B; zakladatel 18. 12. 2026: „Hned po opravách A“): výsledek nástroje
 * je snímek záznamů, kterých se týká, a když se záznam potom změní jinou cestou (úprava položek na kartě, nahrazená karta,
 * přepsaný koncept, přijetí v portálu), snímek už neplatí. Čeho se týká, říká výsledek sám, bez větvení podle
 * nástroje nebo druhu záznamu: záznamy, kterých se dotkl ({@see ToolOutcome::$touched}), čekající karta, o které mluví
 * ({@see ToolOutcome::$waitingCardId}), a agregáty, které zapsala jeho akce ({@see ToolOutcome::$actionInvocationId}, příčina
 * událostí; tak i karta, kterou volání založilo).
 *
 * Verze záznamu je pořadí poslední události jeho vlastního agregátu v logu (`domain_events.seq`). Události, jejichž typ
 * stav záznamu nemění ({@see LeavesRecordUnchanged}: PDF, otevření v portálu, připomínka karty), se nepočítají.
 *
 * TODO(#1717): hlídá se jen změna samotného záznamu, ne změny navázaných záznamů: platba a její storno u faktury, termíny,
 * nabídky, doklady a náklady u zakázky. Vazba přes `job_id` dávala falešné značky (fotka, koncept faktury, platba označí
 * zakázku); správně by chtěla na typech události značku „mění navázaný záznam“. Nehlídají se ani akce, které na agregátu
 * událost nezapíšou.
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
     * Pořadí poslední události, která mění některý ze záznamů `$ids` (událost jeho vlastního agregátu mimo typy
     * {@see LeavesRecordUnchanged}), u záznamů, které v logu nějakou mají. Jeden dotaz nad indexem `(company_id, aggregate_id, seq)`.
     *
     * @param  list<string>  $ids
     * @return array<string, int>
     */
    private static function latest(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $unchanged = array_values(array_map(fn (EventType $type): string => $type->name(), array_filter(app(EventTypes::class)->all(), fn (EventType $type): bool => $type instanceof LeavesRecordUnchanged)));
        $rows = DB::table('domain_events')->where('company_id', CompanyContext::active())->whereIn('aggregate_id', $ids)->whereNotIn('type', $unchanged)
            ->groupBy('aggregate_id')->selectRaw('aggregate_id, max(seq) as seq')->get();

        $latest = [];
        foreach ($rows as $row) {
            if (is_string($row->aggregate_id) && is_numeric($row->seq)) {
                $latest[$row->aggregate_id] = (int) $row->seq;
            }
        }

        return $latest;
    }
}

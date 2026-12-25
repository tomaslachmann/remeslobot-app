<?php

namespace App\Domain\Assistant\ToolMemory;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\WritesOnOtherAggregate;
use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\EventType;
use App\Domain\Events\EventTypes;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Domain\Events\LinksAggregates;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Platnost snímku v paměti nástrojů (#1717, varianta B; zakladatel 18. 12. 2026: „Hned po opravách A“): výsledek nástroje
 * je snímek záznamů, kterých se týká, a když se záznam potom změní jinou cestou (úprava položek na kartě, nahrazená karta,
 * přepsaný koncept, přijetí v portálu), snímek už neplatí. Čeho se týká, říká výsledek sám, bez větvení podle
 * nástroje nebo druhu záznamu: záznamy, kterých se dotkl (`ToolOutcome::$memory->touched`), záznamy, jejichž data nese vložená
 * (`ToolOutcome::$memory->watched`: zákazník, návštěvy a dohody ve čtení zakázky, zakázky a dohody ve čtení člověka), čekající
 * karta, o které mluví (`ToolOutcome::$cards->waitingId`, u odmítnutí nad kartou `ToolOutcome::$cards->presentedIds`), a agregáty, které zapsala jeho akce
 * ({@see ToolOutcome::$actionInvocationId}, příčina událostí; tak i karta, kterou volání založilo).
 *
 * Verze záznamu je pořadí poslední události v logu (`domain_events.seq`), která jeho stav mění: událost jeho vlastního
 * agregátu, nebo událost jiného agregátu, jejíž typ říká, že mění i tenhle záznam ({@see ChangesLinkedRecord}: platba,
 * storno a dobropis u faktury, oprava u paměti, koncept dokladu u zakázky). Události, jejichž typ stav záznamu nemění
 * ({@see LeavesRecordUnchanged}: PDF, otevření v portálu, připomínka karty), se nepočítají. Záznam, jehož události patří
 * jinému agregátu (dohoda a její verze, {@see WritesOnOtherAggregate}), se hlídá podle toho agregátu, ať ho nástroj
 * přečetl jakkoli.
 *
 * Co se nehlídá: navázaný záznam bez značky na typu události a bez adresy ve výsledku (vazba přes `job_id` naplošno
 * dávala falešné značky), záznam, který po čtení teprve přibyl, a zápis, který na agregátu událost nezapíše.
 *
 * Čte ve firmě z `CompanyContext::run()` volajícího (RLS logu), při složení bloku paměti i při zápisu každého výsledku,
 * který nese adresu, kartu nebo zapsaný agregát ({@see ToolMemory::record()}).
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
        $ids = [...array_map(fn (RecordAddress $address): string => self::aggregate($address)->id, [...$outcome->memory->touched, ...$outcome->memory->watched]), $outcome->cards->waitingId, ...$outcome->cards->presentedIds];
        if ($outcome->actionInvocationId !== null) {
            $ids = [...$ids, ...DB::table('domain_events')->where('causation_id', $outcome->actionInvocationId)->distinct()->pluck('aggregate_id')->all()];
        }
        $ids = array_values(array_unique(array_filter($ids, fn (mixed $id): bool => is_string($id))));
        $latest = self::latest($ids);

        return array_combine($ids, array_map(fn (string $id): int => $latest[$id] ?? 0, $ids));
    }

    /**
     * Agregát, na který se zapisují události záznamu `$address` ({@see RecordKinds::touchedBy()}); adresa mimo šuplík je jím sama.
     * TODO(#1717): u druhu s {@see WritesOnOtherAggregate} je to dotaz na adresu (u výpisu dohod jeden na dohodu), ne jeden na výsledek.
     */
    private static function aggregate(RecordAddress $address): RecordAddress
    {
        try {
            return app(RecordKinds::class)->touchedBy($address);
        } catch (Rejection) {
            return $address;
        }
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
     * Pořadí poslední události, která mění některý ze záznamů `$ids`, u záznamů, které v logu nějakou mají: událost jeho
     * vlastního agregátu mimo typy {@see LeavesRecordUnchanged} (jeden dotaz nad indexem `(company_id, aggregate_id, seq)`)
     * a událost, která ho mění jako navázaný záznam ({@see linked()}).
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
        foreach ([...$rows->all(), ...self::linked($ids)] as $row) {
            if (is_string($row->aggregate_id) && is_numeric($row->seq)) {
                $latest[$row->aggregate_id] = max($latest[$row->aggregate_id] ?? 0, (int) $row->seq);
            }
        }

        return $latest;
    }

    /**
     * Poslední události, které mění některý ze záznamů `$ids` jako navázaný záznam: typ {@see ChangesLinkedRecord} říká,
     * které pole payloadu jeho ID nese. Jeden dotaz na pole. Pole, které typ zapisuje i jako typovanou vazbu
     * ({@see LinksAggregates}, `job_id`), se čte ze sloupce s indexem `(company_id, job_id, seq)`; platby a storna podle
     * dokladu čte částečný index `domain_events_payment_document`.
     * TODO(#1717): `original_document_id` a `supersedes_id` index nad výrazem nemají a čtou události firmy daného typu.
     *
     * @param  list<string>  $ids
     * @return list<stdClass> řádky `aggregate_id` (ID navázaného záznamu) a `seq`
     */
    private static function linked(array $ids): array
    {
        $types = [];
        foreach (app(EventTypes::class)->all() as $type) {
            foreach ($type instanceof ChangesLinkedRecord ? $type->linkedRecords() : [] as $field) {
                $types[self::column($type, $field)][] = $type->name();
            }
        }
        $rows = [];
        foreach ($types as $linked => $names) {
            $rows = [...$rows, ...DB::table('domain_events')->where('company_id', CompanyContext::active())->whereIn('type', $names)->whereIn($linked, $ids)
                ->groupBy($linked)->select($linked.' as aggregate_id')->selectRaw('max(seq) as seq')->get()->all()];
        }

        return $rows;
    }

    /**
     * Kde log nese pole payloadu `$field` typu `$type`: typovaný sloupec vazby stejného jména, když ho typ plní z payloadu
     * ({@see LinksAggregates::links()} ho pro payload se zkušební hodnotou ve všech polích vrátí s ní, ne s ID agregátu),
     * jinak pole payloadu.
     */
    private static function column(EventType $type, string $field): string
    {
        $probe = (string) Str::uuid7();
        $links = $type instanceof LinksAggregates ? $type->links((string) Str::uuid7(), array_fill_keys(array_keys($type->payload()), $probe)) : [];

        return ($links[$field] ?? null) === $probe ? $field : 'payload->'.$field;
    }
}

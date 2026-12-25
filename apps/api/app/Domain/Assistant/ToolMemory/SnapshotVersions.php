<?php

namespace App\Domain\Assistant\ToolMemory;

use App\Domain\Actions\InvocationTrail;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\WritesOnOtherAggregate;
use App\Domain\Events\ChangesLinkedRecord;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventType;
use App\Domain\Events\EventTypes;
use App\Domain\Events\LeavesRecordUnchanged;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Platnost snímku v paměti nástrojů (#1717, varianta B; zakladatel 18. 12. 2026: „Hned po opravách A“): výsledek nástroje
 * je snímek záznamů, kterých se týká, a když se záznam potom změní jinou cestou (úprava položek na kartě, nahrazená karta,
 * přepsaný koncept, přijetí v portálu), snímek už neplatí. Čeho se týká, říká výsledek sám, bez větvení podle
 * nástroje nebo druhu záznamu: záznamy, kterých se dotkl ({@see ToolOutcome::$touched}), záznamy, jejichž data nese vložená
 * ({@see ToolOutcome::$watched}: zákazník, návštěvy a dohody ve čtení zakázky, zakázky a dohody ve čtení člověka), čekající
 * karta, o které mluví ({@see ToolOutcome::$waitingCardId}, u odmítnutí nad kartou {@see ToolOutcome::$presentedCardIds}), a agregáty, které zapsala jeho akce
 * ({@see ToolOutcome::$actionInvocationId}, příčina událostí; tak i karta, kterou volání založilo).
 *
 * Verze snímku není pořadí v logu (`seq` se commituje mimo pořadí), ale hranice čtení (#2373, důkaz
 * v `docs/architektura/assistant-core.md`, „Jak se pozná změna“): před během nástroje se zachytí hranice transakcí
 * ({@see open()}) a s výsledkem se uloží hranice, ID záznamů a ID všech akcí, které volání provedlo ({@see about()}).
 * Snímek je změněný, když v logu existuje událost s transakcí od hranice výš, kterou neprovedlo volání samo a která stav
 * některého z těch záznamů mění ({@see changed()}): událost jeho vlastního agregátu, nebo událost jiného agregátu,
 * jejíž typ říká, že mění i tenhle záznam ({@see ChangesLinkedRecord}: platba, storno a dobropis u faktury, oprava
 * u paměti, koncept dokladu u zakázky). Události, jejichž typ stav záznamu nemění ({@see LeavesRecordUnchanged}: PDF,
 * otevření v portálu, připomínka karty), se nepočítají. Záznam, jehož události patří jinému agregátu (dohoda a její verze,
 * {@see WritesOnOtherAggregate}), se hlídá podle toho agregátu, ať ho nástroj přečetl jakkoli.
 *
 * Co se nehlídá: navázaný záznam bez značky na typu události a bez adresy ve výsledku (vazba přes `job_id` naplošno
 * dávala falešné značky), záznam, který po čtení teprve přibyl, a zápis, který na agregátu událost nezapíše.
 *
 * Při zápisu výsledku se log nečte, jen u akce jedním dotazem (které agregáty zapsala); verze se počítá až při čtení
 * (blok paměti, opora částek), jedním dotazem za všechny záznamy. Čte ve firmě z `CompanyContext::run()` volajícího (RLS logu).
 *
 * @phpstan-type Snapshot array{boundary: string, ids: non-empty-list<string>, actions: list<string>}
 */
final readonly class SnapshotVersions
{
    /** Hranice obnoveného volání: každá cizí událost jeho záznamů je novější. */
    private const string NO_BOUNDARY = '0';

    public function __construct(private EventLog $events, private InvocationTrail $trail) {}

    /**
     * Před během nástroje, dřív než cokoli přečte: hranice čtení a značka akcí procesu. Volání, které obnovený tah
     * provádí podruhé (`$resumed`), hranici nedostane: akce při něm vrací uložený výsledek z prvního provedení, tedy
     * stav starší než hranice zachycená teď, a nová hranice by ho vydávala za čerstvý.
     *
     * @return array{boundary: string, mark: int}
     */
    public function open(bool $resumed): array
    {
        return ['boundary' => $resumed ? self::NO_BOUNDARY : $this->events->boundary(), 'mark' => $this->trail->mark()];
    }

    /**
     * Čeho se výsledek `$outcome` volání otevřeného jako `$opened` týká: hranice, ID záznamů a ID akcí, které volání
     * provedlo. Výsledek bez záznamu vrátí `null`, takový snímek se nikdy nezastará a oporou z dřívějšího tahu není.
     *
     * @param  array{boundary: string, mark: int}  $opened
     * @return Snapshot|null
     */
    public function about(array $opened, ToolOutcome $outcome): ?array
    {
        $ids = [...array_map(fn (RecordAddress $address): string => self::aggregate($address)->id, [...$outcome->touched, ...$outcome->watched]), $outcome->waitingCardId, ...$outcome->presentedCardIds];
        if ($outcome->actionInvocationId !== null) {
            $ids = [...$ids, ...DB::table('domain_events')->where('causation_id', $outcome->actionInvocationId)->distinct()->pluck('aggregate_id')->all()];
        }
        $ids = array_values(array_unique(array_filter($ids, fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));
        // Obnovené volání akci znovu neprovádí vždy ({@see \App\Domain\Actions\Actions::completed()}): akce z výsledku k vlastním patří i tak.
        $actions = array_values(array_unique(array_filter([...$this->trail->since($opened['mark']), $outcome->actionInvocationId])));

        return $ids === [] ? null : ['boundary' => $opened['boundary'], 'ids' => $ids, 'actions' => $actions];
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
     * Co o svém snímku nese záznam paměti `$record`, nebo `null`: záznam bez záznamů, nebo zapsaný před #2373 (tvar
     * `{id: seq}`), se čte jako záznam bez verze.
     *
     * @return Snapshot|null
     */
    public static function stored(ToolRecord $record): ?array
    {
        $about = $record->about ?? [];
        $ids = array_values(array_filter(is_array($about['ids'] ?? null) ? $about['ids'] : [], fn (mixed $id): bool => is_string($id) && Str::isUuid($id)));
        $boundary = $about['boundary'] ?? null;

        return $ids === [] || ! is_string($boundary) || ! ctype_digit($boundary) ? null : [
            'boundary' => $boundary,
            'ids' => $ids,
            'actions' => array_values(array_filter(is_array($about['actions'] ?? null) ? $about['actions'] : [], is_string(...))),
        ];
    }

    /**
     * Záznamy paměti `$records`, jejichž snímek se změnil: `{id záznamu paměti: true}`. Záznam bez verze se nikdy
     * nezastará. Jeden dotaz za všechny záznamy: větev pro vlastní agregát (index `(company_id, aggregate_id, seq)`)
     * a větev na každé pole payloadu, kterým typ události jmenuje navázaný záznam ({@see ChangesLinkedRecord}; platby
     * a storna podle dokladu čte částečný index `domain_events_payment_document`). Hranice vyšší než transakce, které
     * databáze zná (obnova ze zálohy), znamená změněný.
     * TODO(#1717): `job_id`, `original_document_id` a `supersedes_id` index nad výrazem nemají a čtou události firmy daného typu.
     *
     * @param  list<ToolRecord>  $records
     * @return array<string, true>
     */
    public function changed(array $records): array
    {
        $watched = [];
        foreach ($records as $record) {
            ['boundary' => $boundary, 'ids' => $ids, 'actions' => $actions] = self::stored($record) ?? ['boundary' => '', 'ids' => [], 'actions' => []];
            foreach ($ids as $id) {
                $watched[] = ['rid' => $record->id, 'boundary' => $boundary, 'actions' => $actions, 'id' => $id];
            }
        }
        if ($watched === []) {
            return [];
        }
        $company = CompanyContext::active();
        $foreign = 'e.tx_id >= w.boundary::xid8 and not coalesce(jsonb_exists(w.actions, e.causation_id::text), false)';
        $unchanged = array_map(fn (EventType $type): string => $type->name(), array_filter(app(EventTypes::class)->all(), fn (EventType $type): bool => $type instanceof LeavesRecordUnchanged));
        $branches = [
            'select w.rid from watched w where w.boundary::xid8 > pg_snapshot_xmax(pg_current_snapshot())',
            "select w.rid from watched w join domain_events e on e.company_id = ? and e.aggregate_id = w.id::uuid where e.type <> all(?::text[]) and {$foreign}",
        ];
        $bindings = [json_encode($watched, JSON_THROW_ON_ERROR), $company, self::names($unchanged)];
        foreach (self::linked() as $field => $names) {
            $branches[] = "select w.rid from watched w join domain_events e on e.company_id = ? and e.type = any(?::text[]) and e.payload->>'{$field}' = w.id where {$foreign}";
            array_push($bindings, $company, self::names($names));
        }
        $rows = DB::select('with watched as materialized (select * from jsonb_to_recordset(?::jsonb) as w(rid text, boundary text, actions jsonb, id text)) '.implode(' union ', $branches), $bindings);

        return array_fill_keys(array_filter(array_column($rows, 'rid'), is_string(...)), true);
    }

    /**
     * Typy událostí, které mění navázaný záznam, podle pole payloadu, které jeho ID nese: `{pole: [typy]}`. Pole říká
     * typ sám ({@see ChangesLinkedRecord::linkedRecords()}) a čte se z payloadu, kam ho log vždy zapisuje.
     *
     * @return array<string, list<string>>
     */
    private static function linked(): array
    {
        $types = [];
        foreach (app(EventTypes::class)->all() as $type) {
            foreach ($type instanceof ChangesLinkedRecord ? $type->linkedRecords() : [] as $field) {
                $types[$field][] = $type->name();
            }
        }

        return $types;
    }

    /**
     * Jména typů událostí jako pole textů pro Postgres.
     *
     * @param  array<array-key, string>  $names
     */
    private static function names(array $names): string
    {
        return '{'.implode(',', $names).'}';
    }
}

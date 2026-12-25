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
 * nástroje nebo druhu záznamu: záznamy, kterých se dotkl (`ToolOutcome::$memory->touched`), záznamy, jejichž data nese vložená
 * (`ToolOutcome::$memory->watched`: zákazník, návštěvy a dohody ve čtení zakázky, zakázky a dohody ve čtení člověka, náklady s nerozhodnutou účtenkou v návrhu faktury), čekající
 * karta, o které mluví (`ToolOutcome::$cards->waitingId`, u odmítnutí nad kartou `ToolOutcome::$cards->presentedIds`), a agregáty, které zapsala jeho akce
 * ({@see ToolOutcome::$actionInvocationId}, příčina událostí; tak i karta, kterou volání založilo).
 *
 * Verze snímku není pořadí v logu (`seq` se commituje mimo pořadí), ale hranice čtení (#2373, důkaz
 * v `docs/architektura/assistant-core.md`, „Jak se pozná změna“): před během nástroje se zachytí hranice transakcí
 * ({@see open()}) a s výsledkem se uloží hranice, ID záznamů a ID všech akcí, které volání provedlo ({@see about()}).
 * Snímek je změněný, když v logu existuje událost s transakcí od hranice výš, kterou neprovedlo volání samo a která stav
 * některého z těch záznamů mění ({@see changed()}): událost jeho vlastního agregátu, nebo událost jiného agregátu,
 * jejíž typ říká, že mění i tenhle záznam ({@see ChangesLinkedRecord}: platba, storno a dobropis u faktury, oprava
 * u paměti, koncept dokladu, nabídka a termín u zakázky, založení zakázky a změna jejího zákazníka u člověka, sloučení u sloučeného člověka). Události, jejichž typ stav záznamu nemění ({@see LeavesRecordUnchanged}: PDF,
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
    /** Hranice volání s uloženým výsledkem (obnovené, přehraná akce): každá cizí událost jeho záznamů je novější. */
    private const string NO_BOUNDARY = '0';

    public function __construct(private EventLog $events, private InvocationTrail $trail) {}

    /**
     * Před během nástroje, dřív než cokoli přečte: hranice čtení a značka akcí procesu. Volání, které obnovený tah
     * provádí podruhé (`$resumed`), hranici nedostane: jeho výsledek může nést stav z prvního provedení, starší než
     * hranice zachycená teď, a nová hranice by ho vydávala za čerstvý.
     *
     * @return array{boundary: string, mark: int, replays: int}
     */
    public function open(bool $resumed): array
    {
        return ['boundary' => $resumed ? self::NO_BOUNDARY : $this->events->boundary(), 'mark' => $this->trail->mark(), 'replays' => $this->trail->replays()];
    }

    /**
     * Čeho se výsledek `$outcome` volání otevřeného jako `$opened` týká: hranice, ID záznamů a ID akcí, které volání
     * provedlo. Výsledek bez záznamu vrátí `null`, takový snímek se nikdy nezastará a oporou z dřívějšího tahu není.
     * Volání, kterému některá akce vrátila uložený výsledek (klíč ze zprávy, druhé volání z téže zprávy), hranici
     * nedostane stejně jako obnovené: uložený výsledek je starší než každá hranice zachycená teď.
     *
     * @param  array{boundary: string, mark: int, replays: int}  $opened
     * @return Snapshot|null
     */
    public function about(array $opened, ToolOutcome $outcome): ?array
    {
        $ids = [...array_map(fn (RecordAddress $address): string => self::aggregate($address)->id, [...$outcome->memory->touched, ...$outcome->memory->watched]), $outcome->cards->waitingId, ...$outcome->cards->presentedIds];
        if ($outcome->actionInvocationId !== null) {
            $ids = [...$ids, ...DB::table('domain_events')->where('causation_id', $outcome->actionInvocationId)->distinct()->pluck('aggregate_id')->all()];
        }
        $ids = array_values(array_unique(array_filter($ids, fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));
        $actions = array_values(array_unique(array_filter([...$this->trail->since($opened['mark']), $outcome->actionInvocationId])));

        $boundary = $this->trail->replays() > $opened['replays'] ? self::NO_BOUNDARY : $opened['boundary'];

        return $ids === [] ? null : ['boundary' => $boundary, 'ids' => $ids, 'actions' => $actions];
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
     * Záznamy paměti `$records`, jejichž snímek se změnil: `{id záznamu paměti: true}`. Záznam bez verze se nikdy
     * nezastará. Jeden dotaz za všechny záznamy: větev pro vlastní agregát (index `(company_id, aggregate_id, seq)`)
     * a větev na každé pole payloadu, kterým typ události jmenuje navázaný záznam ({@see ChangesLinkedRecord}; platby
     * a storna podle dokladu čte částečný index `domain_events_payment_document`). Hranice vyšší než transakce, které
     * databáze zná (obnova ze zálohy), znamená změněný.
     * TODO(#2386): `job_id`, `original_document_id`, `supersedes_id`, `from_person_id`, `customer_person_id` a `previous_customer_person_id` index nad výrazem nemají a čtou události firmy daného typu.
     *
     * @param  list<ToolRecord>  $records
     * @return array<string, true>
     */
    public function changed(array $records): array
    {
        $watched = [];
        foreach ($records as $record) {
            $about = $record->about;
            foreach ($about === null ? [] : $about['ids'] as $id) {
                $watched[] = ['rid' => $record->id, 'boundary' => $about['boundary'] ?? self::NO_BOUNDARY, 'actions' => $about['actions'] ?? [], 'id' => $id];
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

<?php

namespace App\Domain\Assistant\Tools\AnswerSearch;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\SearchAnswer\SearchAnswerCheck;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Tools\Attempts\AnswerAttempts;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Assistant\Tools\Placeholders\ClaimText;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordTotal;
use App\Support\Tenancy\CompanyContext;

/**
 * Odpověď na hledání v šuplíku `answer_search(text, refs, totals)` (#845, CONTEXT: Hledání v šuplíku):
 * Bára řekne řemeslníkovi jednu větu a pod ni položí záznamy, ze kterých ji má (zakladatel 4. 11. 2026:
 * „platí kolo 12“). Větu píše celou sama, i se jmény v pádech (zakladatel 10. 11. 2026: „Model
 * napíše celou větu“, #946). Kód do ní dosazuje jen částky: `{total:n}` je součet n z `totals`,
 * spočítaný znovu při podání ({@see RecordKinds::totalById()}, #930), takže číslo nejde přes její text.
 *
 * Záznamy se při podání čtou znovu přes registr ({@see RecordKinds::row()}), za toho, kdo se ptá:
 * adresu, kterou registr nepřečte (cizí firma, cizí návštěva, neznámý druh), odpověď nést nesmí
 * a Bára dostane návod, jak ji opravit. Nástroj nic nezapisuje: větu se záznamy vrátí a k hledání
 * ji uloží režim ({@see TurnMode::handOver()}).
 *
 * Věta s penězi jde před uložením přes kontrolu ({@see SearchAnswerCheck}): když použila součet, je
 * pod ní druh, který se sčítá, nebo tah sečetl peníze přes {@see GetTotalTool}. Při nálezu má Bára
 * jeden další pokus, po druhém nálezu dostane řemeslník větu bez čísel, bez záznamů pod ní tah končí
 * větou, ať to zkusí jinak. Kroky důvod neúspěchu neukládají, takže nález po chybě kontraktu končí
 * stejně jako druhý nález ({@see MAX_FINDINGS}, stejně jako `reply_customer`).
 *
 * Odpověď má tah jednu. Režim smí volat nástroje souběžně a jádro provede i zbytek odpovědi modelu,
 * proto další podání po úspěšném nic neplatí ani neukládá; platí první.
 *
 * Je to nástroj na odpověď režimu ({@see TurnMode::answerTool()}), do stropu volání se nepočítá,
 * proto si neúspěšné pokusy hlídá sám ({@see MAX_FAILED_CALLS}, {@see AnswerAttempts}).
 */
final readonly class AnswerSearchTool implements Free, TurnTool
{
    public const string NAME = 'answer_search';

    /** Druh, pod kterým výsledek nese větu se záznamy; tvar pro aplikaci má čtení hledání (`DrawerSearchResource`, #848). */
    public const string ANSWER = 'search_answer';

    /** Kolik neúspěšných podání tah unese; třetí tah končí a řemeslník dostane větu, ať to zkusí jinak. */
    public const int MAX_FAILED_CALLS = 3;

    /** Kolik nálezů kontroly tah unese: nález a jeden další pokus. */
    public const int MAX_FINDINGS = 2;

    public const string SAVED = 'Odpověď má řemeslník v šuplíku.';

    public const string NO_ATTEMPTS = 'Pokusy na odpověď došly, nic se neuložilo.';

    private const string EMPTY = 'Věta je prázdná, nic se neuložilo. Napiš ji a zavolej nástroj znovu.';

    private const string MISSING = 'Záznam %s v šuplíku není, nic se neuložilo. Adresu ber z řádku hledání nebo výpisu tak, jak přišla, nebo ji z refs odeber.';

    private const string UNSUPPORTED = 'Věta se neuložila, tohle v ní nemá oporu: %s. Vynech to, nebo částku dej přes {total:n}, a zavolej nástroj znovu.';

    private const string NOT_SAVED = 'Věta se neuložila, je v ní něco bez opory. Vynech to, nebo částku dej přes {total:n}, a zavolej nástroj znovu.';

    private const string TOTAL_PLACE = 'total';

    /** Porušení kontraktu míst `{total:n}`; `not_filled` nenastane, každý součet má částku. */
    private const array TOTAL_WORDING = [
        ClaimText::EMPTY => self::EMPTY,
        ClaimText::MALFORMED => 'Místo pro součet má tvar {%1$s:n}, kde n je pořadí v totals. Nic se neuložilo, oprav větu a zavolej nástroj znovu.',
        ClaimText::MISSING_ITEM => 'Místo {%1$s:%2$d} nemá v totals total_id, nic se neuložilo. Doplň total_id z get_total, nebo místo z věty odstraň.',
        ClaimText::UNUSED => 'Součet %2$d ve větě není, nic se neuložilo. Dej do věty {%1$s:%2$d}, nebo total_id z totals odeber.',
    ];

    private const string DESCRIPTION = 'Odpovíš řemeslníkovi na jeho hledání: do text napiš celou větu tak, jak bys mu ji řekla, a do refs dej adresy záznamů, ze kterých ji máš; uvidí je pod ní. '
        .'Částku z get_total napiš do věty jako {total:n} a její total_id dej do totals, n je jeho pořadí. '
        .'Když nic nemáš, pošli větu s prázdným refs. Odpovědí hledání končí.';

    public function __construct(
        private RecordKinds $kinds,
        private TurnJournal $journal,
        private AssistantPersonas $personas,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(['type' => 'object', 'properties' => [
            'text' => ['type' => 'string', 'maxLength' => 600, 'description' => 'Celá věta pro řemeslníka.'],
            'refs' => ['type' => 'array', 'maxItems' => 20, 'description' => 'Adresy záznamů pod větou, tak jak byly u řádků.', 'items' => ['type' => 'string', 'maxLength' => 120]],
            'totals' => ['type' => 'array', 'maxItems' => 5, 'description' => 'total_id součtů z get_total, v pořadí míst {total:n}.', 'items' => ['type' => 'string', 'maxLength' => 2000]],
        ], 'required' => ['text', 'refs']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Rozsah určuje režim, ne argument modelu. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::DrawerSearch];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        if ($this->journal->steps($run->turn)->succeeded(self::NAME)) {
            return new ToolOutcome(self::SAVED, endsTurn: true);
        }
        $sentence = is_string($call->input['text'] ?? null) ? trim($call->input['text']) : '';
        $actor = $run->actor();

        // Délku věty a počet záznamů odmítne už brána podle schématu (`ToolInputStep`). Takové
        // volání se k nástroji nedostane: nepočítá se do jeho pokusů, ale do stropu volání režimu.
        try {
            [$records, $measured, $totals] = CompanyContext::run($run->turn->companyId, fn (): array => [
                ...$this->records(self::strings($call->input['refs'] ?? null), $actor),
                array_map(fn (string $id): RecordTotal => $this->kinds->totalById($id, $actor), self::strings($call->input['totals'] ?? null)),
            ]);
            $text = new ClaimText($sentence, array_map(self::phrase(...), $totals), self::TOTAL_PLACE, self::TOTAL_WORDING);
            $violation = $text->violation();

            if ($violation !== null) {
                return $this->failed($run, $violation);
            }

            return $measured || $totals !== [] || $this->journal->steps($run->turn)->succeeded(GetTotalTool::NAME)
                ? $this->checked($run, $sentence, $text->rendered(), $records, $totals)
                : self::answer($text->rendered(), $records);
        } catch (Rejection $rejection) {
            return $this->failed($run, $rejection->getMessage());
        }
    }

    /**
     * Řádky záznamů pod větou (stejná adresa dvakrát je pod ní jednou) a jestli je mezi nimi druh, který se sčítá.
     *
     * @param  list<string>  $addresses
     * @return array{array<string, array<string, mixed>>, bool} řádky podle adres
     *
     * @throws Rejection adresa, kterou registr nepřečte
     */
    private function records(array $addresses, Actor $actor): array
    {
        $records = [];
        $measured = false;

        foreach ($addresses as $address) {
            $row = $this->kinds->row($address, $actor) ?? throw new Rejection('record_missing', sprintf(self::MISSING, $address));
            $records[$row->address->toString()] ??= $row->toArray();
            $measured = $measured || $this->kinds->get($row->kind)->measures() !== [];
        }

        return [$records, $measured];
    }

    /**
     * Věta s penězi prochází kontrolou; tu tah zaplatí jen za podání, které má ještě pokus a výsledek
     * nemá (obnovený tah zamítnutou větu znovu neověřuje). Po posledním nálezu jde k hledání věta bez čísel.
     *
     * @param  array<string, array<string, mixed>>  $records
     * @param  list<RecordTotal>  $totals
     *
     * @throws Rejection adresa, kterou registr nepřečte
     */
    private function checked(ToolRun $run, string $sentence, string $rendered, array $records, array $totals): ToolOutcome
    {
        $turn = $run->turn;
        $attempts = $this->attempts();

        if ($attempts->exhausted($turn)) {
            return ToolOutcome::endingError(self::NO_ATTEMPTS);
        }
        if ($this->journal->steps($turn)->hasResultUnder($run->idempotencyKey)) {
            return $attempts->replayed($turn, self::NOT_SAVED, self::MAX_FINDINGS);
        }
        // Až tady, ne v konstruktoru: nástroj žije v singletonu a port modelu čte konfiguraci při každém získání.
        $findings = app(ClaimCheck::class)->findings($turn->companyId, SearchAnswerCheck::NAME, [
            'sentence' => $sentence,
            'today' => CompanyContext::run($turn->companyId, fn (): string => TurnClock::now()->format('Y-m-d')),
            'totals' => array_map(fn (RecordTotal $total): array => ['phrase' => self::phrase($total), 'kind' => $total->kind, 'measure' => $total->measure, 'filters' => $total->filters, 'count' => $total->count], $totals),
            'records' => $this->cited($run, $records),
        ]);

        if ($findings === []) {
            return self::answer($rendered, $records);
        }
        $outcome = $attempts->failed($turn, sprintf(self::UNSUPPORTED, implode('; ', $findings)), limit: self::MAX_FINDINGS);

        return $outcome->endsTurn && $records !== [] ? self::answer($this->withoutNumbers($turn->companyId), $records) : $outcome;
    }

    /**
     * Celé záznamy pod větou: řádek nemusí nést všechno, co Bára v záznamu četla a smí říct.
     * Kontrola dostane záznam tak, jak ho četla Bára ({@see RecordKinds::readForModel()}), ne
     * s tím, co je jen pro aplikaci.
     *
     * @param  array<string, array<string, mixed>>  $records
     * @return list<array<string, mixed>>
     *
     * @throws Rejection adresa, kterou registr nepřečte
     */
    private function cited(ToolRun $run, array $records): array
    {
        return CompanyContext::run($run->turn->companyId, fn (): array => array_values(array_filter(array_map(
            fn (string $address): ?array => $this->kinds->readForModel($address, $run->actor()),
            array_keys($records),
        ))));
    }

    /**
     * Věta bez čísel, složená kódem: záznamy jsou pod ní.
     */
    private function withoutNumbers(string $companyId): string
    {
        $persona = CompanyContext::run($companyId, fn () => $this->personas->of($companyId));

        return $persona->gender->pick('Našla jsem to, ', 'Našel jsem to, ').$persona->tradesmanAddress->pick('podívej se dolů.', 'podívejte se dolů.');
    }

    /**
     * Podání neprošlo: Bára dostane návod a další pokus, dokud nějaký má; pak tah končí. Obnovený
     * tah, který přehrává podání s už zapsaným neúspěchem, za něj druhý pokus neplatí.
     */
    private function failed(ToolRun $run, string $guide): ToolOutcome
    {
        $attempts = $this->attempts();

        return $this->journal->steps($run->turn)->hasResultUnder($run->idempotencyKey)
            ? $attempts->replayed($run->turn, $guide)
            : $attempts->failed($run->turn, $guide);
    }

    /** Registr rozhodnutí brány se bere z kontejneru až tady: závisí na nástrojích, konstruktorem přijít nemůže. */
    private function attempts(): AnswerAttempts
    {
        return new AnswerAttempts($this->journal, app(GateDecisions::class), self::NAME, self::MAX_FAILED_CALLS, self::NO_ATTEMPTS);
    }

    /**
     * @param  array<string, array<string, mixed>>  $records
     */
    private static function answer(string $sentence, array $records): ToolOutcome
    {
        return new ToolOutcome(self::SAVED, block: new Block(self::ANSWER, ['sentence' => $sentence, 'records' => array_values($records)]), endsTurn: true);
    }

    private static function phrase(RecordTotal $total): string
    {
        return SpokenAmount::of($total->value, $total->currency);
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $input): array
    {
        return is_array($input) ? array_values(array_filter($input, is_string(...))) : [];
    }
}

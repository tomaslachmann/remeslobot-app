<?php

namespace App\Domain\Assistant\Tools\AnswerSearch;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Tools\Attempts\AnswerAttempts;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Drawer\Records\RecordKinds;
use App\Support\Tenancy\CompanyContext;

/**
 * Odpověď na hledání v šuplíku `answer_search(text, refs)` (#845, CONTEXT: Hledání v šuplíku): Bára
 * řekne řemeslníkovi jednu větu a pod ni položí záznamy, ze kterých ji má (zakladatel 4. 11. 2026:
 * „platí kolo 12“). Větu píše celou sama, i se jmény v pádech (zakladatel 10. 11. 2026: „Model
 * napíše celou větu“, #946); kód do ní nic nedosazuje, jen hlídá, že záznamy pod ní existují.
 *
 * Záznamy se při podání čtou znovu přes registr ({@see RecordKinds::row()}), za toho, kdo se ptá:
 * adresu, kterou registr nepřečte (cizí firma, cizí návštěva, neznámý druh), odpověď nést nesmí
 * a Bára dostane návod, jak ji opravit. Nástroj nic nezapisuje: větu se záznamy vrátí a k hledání
 * ji uloží režim ({@see TurnMode::handOver()}).
 *
 * Je to nástroj na odpověď režimu ({@see TurnMode::answerTool()}), do stropu volání se nepočítá,
 * proto si neúspěšné pokusy hlídá sám ({@see MAX_FAILED_CALLS}, {@see AnswerAttempts}).
 * TODO(#930): čísla a součty `{total:n}`, které do věty dosadí kód.
 */
final readonly class AnswerSearchTool implements Free, TurnTool
{
    public const string NAME = 'answer_search';

    /** Druh, pod kterým výsledek nese větu se záznamy; tvar pro aplikaci má čtení hledání (`DrawerSearchResource`, #848). */
    public const string ANSWER = 'search_answer';

    /** Kolik neúspěšných podání tah unese; třetí tah končí a řemeslník dostane větu, ať to zkusí jinak. */
    public const int MAX_FAILED_CALLS = 3;

    public const string SAVED = 'Odpověď má řemeslník v šuplíku.';

    public const string NO_ATTEMPTS = 'Pokusy na odpověď došly, nic se neuložilo.';

    private const string EMPTY = 'Věta je prázdná, nic se neuložilo. Napiš ji a zavolej nástroj znovu.';

    private const string MISSING = 'Záznam %s v šuplíku není, nic se neuložilo. Adresu ber z řádku hledání nebo výpisu tak, jak přišla, nebo ji z refs odeber.';

    private const string DESCRIPTION = 'Odpovíš řemeslníkovi na jeho hledání: do text napiš celou větu tak, jak bys mu ji řekla, a do refs dej adresy záznamů, ze kterých ji máš; uvidí je pod ní. '
        .'Když nic nemáš, pošli větu s prázdným refs. Odpovědí hledání končí.';

    public function __construct(private RecordKinds $kinds, private TurnJournal $journal) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(['type' => 'object', 'properties' => [
            'text' => ['type' => 'string', 'maxLength' => 600, 'description' => 'Celá věta pro řemeslníka.'],
            'refs' => ['type' => 'array', 'maxItems' => 20, 'description' => 'Adresy záznamů pod větou, tak jak byly u řádků.', 'items' => ['type' => 'string', 'maxLength' => 120]],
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
        $turn = $run->turn;
        $sentence = is_string($call->input['text'] ?? null) ? trim($call->input['text']) : '';
        $addresses = is_array($call->input['refs'] ?? null) ? array_values(array_filter($call->input['refs'], is_string(...))) : [];
        $records = [];

        // Délku věty a počet záznamů odmítne už brána podle schématu (`ToolInputStep`). Takové
        // volání se k nástroji nedostane: nepočítá se do jeho pokusů, ale do stropu volání režimu.
        if ($sentence === '') {
            return $this->failed($run, self::EMPTY);
        }
        foreach ($addresses as $address) {
            try {
                $row = CompanyContext::run($turn->companyId, fn () => $this->kinds->row($address, $run->actor()));
            } catch (Rejection $rejection) {
                return $this->failed($run, $rejection->getMessage());
            }
            if ($row === null) {
                return $this->failed($run, sprintf(self::MISSING, $address));
            }
            // Stejná adresa dvakrát je pod větou jednou.
            $records[$row->address->toString()] ??= $row->toArray();
        }

        return new ToolOutcome(self::SAVED, block: new Block(self::ANSWER, ['sentence' => $sentence, 'records' => array_values($records)]), endsTurn: true);
    }

    /**
     * Podání neprošlo: Bára dostane návod a další pokus, dokud nějaký má; pak tah končí. Obnovený
     * tah, který přehrává podání s už zapsaným neúspěchem, za něj druhý pokus neplatí. Registr
     * rozhodnutí brány se bere z kontejneru až tady: závisí na nástrojích, konstruktorem přijít nemůže.
     */
    private function failed(ToolRun $run, string $guide): ToolOutcome
    {
        $attempts = new AnswerAttempts($this->journal, app(GateDecisions::class), self::NAME, self::MAX_FAILED_CALLS, self::NO_ATTEMPTS);

        return $this->journal->steps($run->turn)->hasResultUnder($run->idempotencyKey)
            ? $attempts->replayed($run->turn, $guide)
            : $attempts->failed($run->turn, $guide);
    }
}

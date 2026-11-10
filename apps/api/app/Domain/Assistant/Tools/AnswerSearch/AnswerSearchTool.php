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
use App\Domain\Assistant\Tools\Placeholders\ClaimText;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Drawer\Records\Mention;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\People\Names\NameCase;
use App\Support\Tenancy\CompanyContext;

/**
 * Odpověď na hledání v šuplíku `answer_search(text, refs)` (#845, CONTEXT: Hledání v šuplíku): Bára
 * řekne řemeslníkovi jednu větu a pod ni položí záznamy, ze kterých ji má (zakladatel 4. 11. 2026:
 * „platí kolo 12“). Jména a data do věty nepíše, dá na jejich místo `{ref:n}` a dosadí je kód ze
 * záznamu ({@see Mention}): člověka v pádě, který Bára u adresy uvede (zakladatel 10. 11. 2026:
 * „Model řekne pád“), datum návštěvy. Kontrakt míst je stejný jako u odpovědi zákazníkovi
 * ({@see ClaimText}): každé místo má záznam a každý záznam, který do věty něco dosazuje, v ní místo
 * má. Záznam, který nedosazuje nic (paměť), jde jen pod větu. Co který záznam dosadí, vidí Bára
 * u jeho řádku z hledání a výpisu ({@see SourcedResult::MENTION}, #937).
 *
 * Záznamy se při podání čtou znovu přes registr ({@see RecordKinds::row()}), za toho, kdo se ptá:
 * adresu, kterou registr nepřečte (cizí firma, cizí návštěva, neznámý druh), odpověď nést nesmí
 * a Bára dostane návod, jak ji opravit. Nástroj nic nezapisuje: větu se záznamy vrátí a k hledání
 * ji uloží režim ({@see TurnMode::handOver()}).
 *
 * Je to nástroj na odpověď režimu ({@see TurnMode::answerTool()}), do stropu volání se nepočítá,
 * proto si neúspěšné pokusy hlídá sám ({@see MAX_FAILED_CALLS}, {@see AnswerAttempts}).
 * TODO(#922): součty `{total:n}` a kontrola čísel a dat, která Bára napíše mimo místa.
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

    /** Klíč zástupného místa ve větě: `{ref:n}`. */
    public const string KEY = 'ref';

    /** Porušení kontraktu míst slovy hledání ({@see ClaimText}); `%1$s` je klíč místa, `%2$d` pořadí adresy. */
    private const array WORDING = [
        ClaimText::EMPTY => 'Věta je prázdná, nic se neuložilo. Napiš ji a zavolej nástroj znovu.',
        ClaimText::MALFORMED => 'Zástupné místo má tvar {%1$s:n}, kde n je pořadí adresy v refs od jedné; nic se neuložilo. Oprav větu a zavolej nástroj znovu.',
        ClaimText::MISSING_ITEM => 'Místo {%1$s:%2$d} nemá v refs adresu, nic se neuložilo. Doplň adresu záznamu, nebo místo z věty odstraň.',
        ClaimText::NOT_FILLED => 'Záznam %2$d z refs se do věty nedosazuje, jde jen pod ni. Nic se neuložilo, řekni to vlastními slovy bez {%1$s:%2$d}.',
        ClaimText::UNUSED => 'Záznam %2$d z refs nemá ve větě místo, nic se neuložilo. Dej do věty {%1$s:%2$d}, nebo adresu z refs odeber.',
    ];

    private const string MISSING = 'Záznam %s v šuplíku není, nic se neuložilo. Adresu ber z řádku hledání nebo výpisu tak, jak přišla, nebo ji z refs odeber.';

    private const string DESCRIPTION = 'Odpoví řemeslníkovi na jeho hledání: jedna věta a pod ní záznamy, ze kterých ji máš. Do refs dej adresy těch záznamů. '
        .'Za {ref:n}, kde n je pořadí adresy v refs od jedné, se do věty dosadí to, co má řádek toho záznamu v '.SourcedResult::MENTION.', a nic dalšího z něj; sama to do věty už nepiš. '
        .'Kdyby dva lidé dali ve větě totéž, dosadí se u obou celé jméno z title v 1. pádě. '
        .'Třeba „Naposledy jsi byl u {ref:1} {ref:2}.“ s člověkem v genitive a jeho návštěvou dá „Naposledy jsi byl u Nováka 14. 9.“ '
        .'Jméno jde dosadit i v pádě, který uvedeš v case; jiný pád než nabízené neumíme, tak větu postav na ně nebo na první pád. '
        .'Paměť ve větě místo nemá, její řádek je bez '.SourcedResult::MENTION.': řekni ji vlastními slovy a její adresu dej jen do refs; '
        .'u záznamu, který máš jen z get_record, ti '.SourcedResult::MENTION.' ukáže jeho řádek z hledání nebo výpisu. '
        .'Když nic nemáš, pošli větu s prázdným refs. Odpovědí hledání končí.';

    public function __construct(private RecordKinds $kinds, private TurnJournal $journal) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(['type' => 'object', 'properties' => [
            'text' => ['type' => 'string', 'maxLength' => 600, 'description' => 'Věta pro řemeslníka se zástupnými místy {ref:n}.'],
            'refs' => ['type' => 'array', 'maxItems' => 20, 'description' => 'Záznamy pod větou.', 'items' => ['type' => 'object', 'properties' => [
                'address' => ['type' => 'string', 'maxLength' => 120, 'description' => 'Adresa záznamu tak, jak byla u řádku.'],
                'case' => ['type' => 'string', 'enum' => NameCase::values(), 'description' => 'Pád jména ve větě: genitive 2., dative 3., accusative 4., instrumental 7. První pád: pole vynech.'],
            ], 'required' => ['address']]],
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
        $text = is_string($call->input['text'] ?? null) ? $call->input['text'] : '';
        $refs = is_array($call->input['refs'] ?? null) ? array_values(array_filter($call->input['refs'], is_array(...))) : [];
        $rows = [];
        $cases = [];

        // Délku věty, počet záznamů i pád mimo nabídku odmítne už brána podle schématu (`ToolInputStep`).
        // Takové volání se k nástroji nedostane: nepočítá se do jeho pokusů, ale do stropu volání režimu.
        foreach ($refs as $ref) {
            $address = is_string($ref['address'] ?? null) ? $ref['address'] : '';

            try {
                $row = CompanyContext::run($turn->companyId, fn () => $this->kinds->row($address, $run->actor()));
            } catch (Rejection $rejection) {
                return $this->failed($run, $rejection->getMessage());
            }
            if ($row === null) {
                return $this->failed($run, sprintf(self::MISSING, $address));
            }
            $rows[] = $row;
            $cases[] = is_string($ref['case'] ?? null) ? NameCase::tryFrom($ref['case']) : null;
        }
        $sentence = new ClaimText($text, self::phrases($rows, $cases), self::KEY, self::WORDING);
        $violation = $sentence->violation();

        if ($violation !== null) {
            return $this->failed($run, $violation);
        }
        $records = [];
        // Stejný záznam ve větě dvakrát (v různých pádech) je pod ní jednou.
        foreach ($rows as $row) {
            $records[$row->address->toString()] ??= $row->toArray();
        }

        return new ToolOutcome(self::SAVED, block: new Block(self::ANSWER, ['sentence' => trim($sentence->rendered()), 'records' => array_values($records)]), endsTurn: true);
    }

    /**
     * Co každý záznam dosadí do věty. Když by dva různé záznamy daly stejný text (dva Novákové),
     * řemeslník by je ve větě nerozeznal: dosadí se u nich celé pojmenování ({@see Mention::full()}).
     *
     * @param  list<RecordRow>  $rows
     * @param  list<NameCase|null>  $cases
     * @return list<string|null>
     */
    private static function phrases(array $rows, array $cases): array
    {
        $phrases = array_map(fn (RecordRow $row, ?NameCase $case) => $row->mention->in($case), $rows, $cases);
        $addresses = [];

        foreach ($rows as $index => $row) {
            if ($phrases[$index] !== null) {
                $addresses[$phrases[$index]][$row->address->toString()] = true;
            }
        }

        return array_map(
            fn (?string $phrase, RecordRow $row) => $phrase !== null && count($addresses[$phrase]) > 1 ? $row->mention->full() : $phrase,
            $phrases,
            $rows,
        );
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

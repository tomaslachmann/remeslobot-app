<?php

namespace App\Domain\Assistant\ClaimChecks;

use App\Domain\Actions\Action;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\RestoredTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Internal\TurnSteps;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Subjects\HistoryEnvelope;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\ToolMemory\ToolRecord;
use App\Domain\Assistant\Tools\CheckEvidence;
use App\Domain\Assistant\Tools\OwnWording;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\CustomerTurnWindow;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Closure;

/**
 * Podklady kontroly ({@see ClaimCheck}): co ví kód a model neposílá. Otázky řemeslníkovi, které tah
 * doopravdy položil nebo na které odkázal (rozhodnutí manažera k #626), co v tahu udělaly
 * nástroje, které něco provádějí ({@see performed()}, #745, #137), a podklady ze zdroje tahu, třeba slova řemeslníka v navazujícím tahu (#731). Není to druh
 * tvrzení: kontrola je nehodnotí, jen se o ně odpověď opírá, a tvrzení s `rests_on` platí jen v tahu,
 * který ten podklad doopravdy dostal. Za koho parťák mluví (#1061), aby kontrola poznala, že „pan Hájek“
 * je řemeslník. Co v tahu doložil sám nástroj ({@see CheckEvidence}, #1208), třeba pohled do kalendáře.
 * Zvlášť dává zprávy zákazníka z rozhovoru ({@see customerSaidIn()}, #1208) a co mu parťák dřív poslal
 * ({@see assistantSaidIn()}, #84).
 *
 * @phpstan-import-type Envelope from HistoryEnvelope
 */
final readonly class CheckFacts
{
    public function __construct(private TurnJournal $journal, private TurnQuestion $questions, private TurnSources $sources, private CustomerPersonas $personas, private TurnTools $tools, private RoomTimeline $timeline, private TurnRestore $restore, private ToolMemory $memory) {}

    /**
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    public function of(AssistantTurn $turn): array
    {
        $questions = array_map(fn (array $content) => ['kind' => ClaimCheck::TRADESMAN_QUESTION, 'content' => $content], $this->questions->askedContents($turn));
        $steps = $this->journal->steps($turn);
        $source = CompanyContext::run($turn->companyId, fn (): array => $this->sources->of($turn)->checkFacts($turn));

        $speaksFor = $this->personas->of($turn->companyId)->principal()->data();

        return [...$questions, ...$source, ...$this->evidence($turn, $steps), ...($speaksFor === null ? [] : [['kind' => ClaimCheck::SPEAKS_FOR, 'content' => [ClaimCheck::ROLE => ClaimCheck::ROLE_TRADESMAN, ...$speaksFor]]])];
    }

    /**
     * Co v tomto tahu vrátily nástroje (#1717): volání, která skončila bez chyby, se vstupem a výsledkem tak, jak ho
     * model dostal ({@see RestoredTurn::succeeded()}), i zápisové a návrhové (text karty s částkou, kterou spočítal kód).
     * Kód výsledek nečte, jen ho předá; co nástroje vrátily v dřívějších tazích, dává zvlášť {@see earlierResults()}.
     * Nástroje s vlastním zněním Báry ({@see OwnWording}: otázky řemeslníkovi, vlastní zpráva zákazníkovi, zápis do
     * Zápisníku, text dokumentu a protokolu, zápis paměti a poptávky) tu nejsou: znění napsala sama a nic nedokládá
     * (review #1892 S2: nepodložená částka v otázce by jinak stála doslova v podkladech; review #2352 kolo 2 S2: totéž
     * u textu, který si sama uložila).
     *
     * `result` je jen to, co vrátil nástroj. Co se k němu Báře vybavilo z paměti, je zvlášť v `recalled` s větou o původu
     * u každé vzpomínky (#2378): paměť není výsledek nástroje a její opora záleží na tom, kdo to řekl. Rady jádra nic
     * nedokládají, kontrola je nedostává.
     *
     * @return list<array{tool: string, input: array<string, mixed>, result: string, recalled?: string}>
     */
    public function results(RestoredTurn $restored): array
    {
        return array_map(fn (array $pair): array => ['tool' => $pair[0]->name, 'input' => $pair[0]->input, 'result' => $pair[1]->content, ...self::recalled($pair[1])], $this->evidencing($restored));
    }

    /** @return list<array{ToolCall, ToolResult}> úspěšná volání tahu bez nástrojů s vlastním zněním Báry ({@see OwnWording}) */
    private function evidencing(RestoredTurn $restored): array
    {
        $own = $this->ownWording();

        return array_values(array_filter($restored->succeeded(), fn (array $pair): bool => ! in_array($pair[0]->name, $own, true)));
    }

    /** @return array{recalled?: string} */
    private static function recalled(ToolResult $result): array
    {
        $recalled = array_column(array_filter($result->notes, fn (array $note): bool => $note['origin'] === ToolResult::RECALLED), 'text');

        return $recalled === [] ? [] : ['recalled' => implode("\n", $recalled)];
    }

    /**
     * Co nástroje vrátily v dřívějších tazích rozhovoru a platí dodnes (#1717, zakladatel 24. 12. 2026: „Ano,
     * i z dřívějšího tahu (Doporučeno)“): záznamy paměti nástrojů, které rozhovor tahu `$prompt` nesl celé a jejichž
     * záznam se od té doby nezměnil ({@see ToolMemory::unchangedIn()}), se vstupem, výsledkem a časem volání. Zastaralý
     * snímek, záznam bez verze, chyba ani výsledek, který se nepřehrává (součet, karta), tu nejsou; nástroje s vlastním
     * zněním Báry ({@see OwnWording}) také ne, podle téže definice jako v {@see results()}: co si sama napsala a uložila,
     * oporu nedá ani o tah později. Kód výsledek nečte, jen ho předá.
     *
     * @return list<array{tool: string, input: array<string, mixed>, result: string, at: string}>
     */
    public function earlierResults(AssistantTurn $turn, Prompt $prompt): array
    {
        $own = $this->ownWording();

        return CompanyContext::run($turn->companyId, function () use ($turn, $prompt, $own): array {
            $timezone = TurnClock::timezone();
            $evidencing = array_filter($this->memory->unchangedIn($turn, $prompt), fn (ToolRecord $record): bool => ! in_array($record->tool_name, $own, true));

            return array_values(array_map(fn (ToolRecord $record): array => ['tool' => $record->tool_name, 'input' => $record->input, 'result' => $record->result, 'at' => SpokenTime::of($record->created_at, $timezone)], $evidencing));
        });
    }

    /** @return list<string> jména nástrojů, jejichž výsledek je znění Báry samé ({@see OwnWording}); jedna definice pro tento tah i dřívější */
    private function ownWording(): array
    {
        return array_values(array_map(fn (TurnTool $tool) => $tool->name(), array_filter($this->tools->all(), fn (TurnTool $tool) => $tool instanceof OwnWording)));
    }

    /**
     * Co v rozhovoru napsal zákazník (#1208): jeho zprávy z okna, které tah viděl (historie a vstupy až po
     * poslední vstup tahu, ne co dorazilo za běhu), od nejstarší. Ve stejném obalu jako historie tahu
     * ({@see HistoryEnvelope}), i s příznakem karantény: zpráva podezřelá z injekce nic nedokládá. Kód text nečte,
     * jen ho předá. Místnost, která zmizela, zprávy nemá.
     *
     * Místnost dává volající (#1281: odpověď v rozhovoru píše do místnosti subjektu tahu, text z myšlení do místnosti
     * zákazníka ze složky). S `$contactPersonId` jen zprávy téhle kontaktní osoby: text pro ni nesmí nést, co v místnosti
     * napsal zákazník (#137).
     *
     * @return list<Envelope>
     */
    public function customerSaidIn(AssistantTurn $turn, string $roomId, ?string $contactPersonId = null): array
    {
        return $this->saidIn($turn, $roomId, fn (RoomMessage $message): bool => $message->author_kind === AuthorKind::Customer
            && ($contactPersonId === null || $message->author_person_id === $contactPersonId), HistoryEnvelope::of(...));
    }

    /**
     * Co parťák zákazníkovi dřív poslal (#84): jeho odchozí zprávy ze stejného okna jako {@see customerSaidIn()},
     * které odešly nebo možná odešly ({@see RoomMessage::mayHaveLeft()}; opravit jde jen takovou, zakladatel 14. 11. 2026).
     * Kontrola z nich pozná, že text mění dřív sdělený údaj, i když se za opravu nevydává; nic nedokládají. Obal
     * historie s `id`, ať kontrola vidí, na kterou zprávu tvrzení `corrects_message` míří. Kód text nečte. S `$contactPersonId`
     * jen zprávy, které dostala tahle kontaktní osoba, bez ní jen zprávy člověku místnosti ({@see Addressee::besideRoom()}, #137).
     *
     * @return list<array<string, mixed>>
     */
    public function assistantSaidIn(AssistantTurn $turn, string $roomId, ?string $contactPersonId = null): array
    {
        return $this->saidIn(
            $turn,
            $roomId,
            fn (RoomMessage $message): bool => $message->direction === MessageDirection::Outbound && $message->author_kind === AuthorKind::Assistant && $message->mayHaveLeft(),
            fn (RoomMessage $message, Timezone $timezone): array => ['id' => $message->id, ...HistoryEnvelope::of($message, $timezone)],
            fn (array $messages): array => self::sentTo($messages, $contactPersonId),
        );
    }

    /**
     * @param  array<int, RoomMessage>  $messages
     * @return array<int, RoomMessage> zprávy kontaktní osobě `$contactPersonId`, bez ní člověku místnosti
     */
    private static function sentTo(array $messages, ?string $contactPersonId): array
    {
        $beside = Addressee::besideRoom(array_values($messages));

        return array_filter($messages, fn (RoomMessage $message): bool => ($beside[$message->id] ?? null)?->id === $contactPersonId);
    }

    /**
     * Zprávy místnosti `$roomId` z okna, které tah viděl ({@see seen()}), vybrané `$keep`, od nejstarší v obalu `$envelope`.
     * Místnost, která zmizela, zprávy nemá.
     *
     * @template T of array<string, mixed>
     *
     * @param  Closure(RoomMessage): bool  $keep
     * @param  Closure(RoomMessage, Timezone): T  $envelope
     * @param  null|Closure(array<int, RoomMessage>): array<int, RoomMessage>  $narrow  zúžení vybraných zpráv naráz
     * @return list<T>
     */
    private function saidIn(AssistantTurn $turn, string $roomId, Closure $keep, Closure $envelope, ?Closure $narrow = null): array
    {
        return CompanyContext::run($turn->companyId, function () use ($turn, $roomId, $keep, $envelope, $narrow): array {
            $room = RoomRedirect::find($roomId);
            $kept = array_filter($room === null ? [] : $this->seen($room->id, $turn->lastInputId), $keep);
            $kept = $narrow === null ? $kept : $narrow($kept);
            $timezone = TurnClock::timezone();

            return array_values(array_map(fn (RoomMessage $message) => $envelope($message, $timezone), $kept));
        });
    }

    /**
     * Zprávy místnosti končící posledním vstupem tahu včetně, nejvýš historie a dávka vstupů zákaznického tahu
     * ({@see CustomerTurnWindow}); tah bez vstupu ze zpráv (tah z podnětů, #1093) do konce místnosti.
     * Okno tahu to není přesně: tah počítá historii před prvním vstupem a vstupy filtruje podle kanálu, takže u tahu
     * s jedním vstupem tu může být až o dávku starších zpráv víc. Čtou se z něj slova zákazníka a dřívější zprávy
     * parťáka (#84); ani jedno nic nedokládá (instrukce kontroly) a okno je širší než historie tahu, takže kontrola
     * vidí aspoň to, co tah, a podle zpráv parťáka pozná i tichou opravu. Přesná logika tahu se proto neopakuje
     * (review #1225, kolo 2).
     * Místnost, která není subjektem tahu (text do jiné místnosti, #1281), poslední vstup tahu nemá: `$lastInputId`
     * se v ní nenajde a čte se, jako by tah vstup neměl, do konce místnosti.
     *
     * @return list<RoomMessage>
     */
    private function seen(string $roomId, ?string $lastInputId): array
    {
        $window = CustomerTurnWindow::HISTORY + CustomerTurnWindow::INPUTS;
        $last = $lastInputId === null ? null : RoomMessage::query()->where('room_id', $roomId)->find($lastInputId);

        return $last === null
            ? $this->timeline->before($roomId, null, $window)
            : [...$this->timeline->before($roomId, $last->id, $window - 1), $last];
    }

    /**
     * Co v tahu vrátily nástroje, které provádějí úkon (třída rizika nástroje je akce, jako ve `FollowUpSource`), od
     * nejstaršího volání. Jen pro odpověď v rozhovoru se zákazníkem: výsledky těch nástrojů jsou psané pro něj, výsledky
     * z rozhovoru s řemeslníkem jsou interní. Proto to nejsou podklady tahu ({@see of()}), dodá je nástroj odpovědi.
     *
     * @return list<array{kind: string, content: array{tool: string, job_title?: mixed, result: string|array<array-key, mixed>}}>
     */
    public function performed(AssistantTurn $turn): array
    {
        $performing = array_map(fn (TurnTool $tool) => $tool->name(), array_filter($this->tools->all(), fn (TurnTool $tool) => is_a($tool->riskType(), Action::class, true)));
        $calls = array_filter($this->evidencing($this->restore->turn($turn)), fn (array $pair): bool => in_array($pair[0]->name, $performing, true));

        return array_values(array_map(fn (array $pair): array => ['kind' => ClaimCheck::TOOL_RESULT, 'content' => ['tool' => $pair[0]->name, ...self::data($pair[1]->content)]], $calls));
    }

    /**
     * Údaje výsledku (JSON na jeho posledním řádku) bez vět nad nimi: ty Báře radí a smí nést i interní dohodu řemeslníka.
     * Výsledek bez údajů je věta sama, třeba že poznámka čeká na řemeslníka. Zakázka je vedle výsledku ({@see ClaimCheck::JOB_TITLE}).
     *
     * @return array{job_title?: mixed, result: string|array<array-key, mixed>}
     */
    private static function data(string $result): array
    {
        $data = json_decode(substr((string) strrchr("\n".$result, "\n"), 1), true);

        if (! is_array($data)) {
            return ['result' => $result];
        }
        $result = array_diff_key($data, [ClaimCheck::JOB_TITLE => true]);

        return $result === $data ? ['result' => $data] : [ClaimCheck::JOB_TITLE => $data[ClaimCheck::JOB_TITLE], 'result' => $result];
    }

    /**
     * Podklady, které doložil sám nástroj z volání, která v tahu skončila bez chyby ({@see CheckEvidence}).
     *
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    private function evidence(AssistantTurn $turn, TurnSteps $steps): array
    {
        $evidence = [];
        foreach (array_filter($this->tools->all(), fn (TurnTool $tool) => $tool instanceof CheckEvidence && $steps->succeeded($tool->name())) as $tool) {
            $calls = $this->restore->succeededCalls($turn, $tool->name());
            $evidence = $calls === [] ? $evidence : [...$evidence, ...$tool->checkEvidence($calls)];
        }

        return $evidence;
    }
}

<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Ai\Message;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Modes\ModeContext;
use App\Domain\Assistant\Modes\PreparesContext;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\SubjectDescription;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\UnfinishedReply;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Memories\Recall\Recalled;
use App\Domain\Memories\Recall\Recollection;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Kontext tahu ve vrstvách 1–6 (návrh §1.2): deterministicky z režimu, firmy, subjektu a vstupů.
 *
 * 1. nástroje režimu ve stabilním pořadí, bez těch, které se tahu podle stavu firmy nenabízejí
 * ({@see TurnTools::forTurn()}); 2. sdílený systém (`constitution.md`); 3. instrukce
 * režimu a jeho rada k počtu volání nástrojů ({@see TurnMode::toolCallNotice()}); 4. firma, obor a region ({@see TradesmanProfile}), persona parťáka ({@see PersonaBrief}),
 * tón firmy k zákazníkovi ({@see ToneBrief}) a za nimi, co přidá režim (scénář, {@see TurnMode::context()}); 5. subjekt
 * ({@see TurnSubject::describe()}) a před ním tón jen pro jeho člověka, vždy jako první, a za tónem pokyny režimu
 * (věta o začátku odpovědi, `ModeContext::$beforeSubject`), hned za ním paměť nástrojů ({@see ToolMemory}, #1660) a pak data
 * režimu (složka myslícího tahu, {@see Dossier}); 6. vstupy v obalu `{source, received_at, body}`, podnět ve vlastním obalu. Vrstvy 2–4
 * jsou stabilní prefix, 5 proměnná část systému, 6 první zpráva rozhovoru. Obnovený tah kontext
 * neskládá znovu, bere ho ze záznamu volání modelu.
 *
 * Za firmou stojí v prefixu ještě to, co má Bára v hlavě pořád ({@see MemoryBrief}, #915): vlastní
 * segment, protože segment firmy sdílí všechny účty firmy a paměť je jiná podle posluchače.
 */
final readonly class TurnContext
{
    /**
     * Nástroj na odpověď ({@see TurnMode::answerTool()}) se do rady režimu nepočítá; větu o něm má jen režim s radou
     * i nástrojem. Počet volání do pojistky kol model neslyší (#1274: pojistka není rozpočet).
     * TODO(#746): texty pro model se ladí s evaly.
     */
    private const string ANSWER_TOOL = ' Odpověď přes %s se do nich nepočítá.';

    /** Poznámky tahu ({@see ToolCallTally::$notesBehind}) se píšou až po ostatních nástrojích (#1197). */
    public const string NOTES_BEHIND = 'Zápis přes %s ještě nemá poslední kroky tahu. Je to paměť pro řemeslníka i pro další tah: když se ho jejich výsledky týkají, přepiš ho před odpovědí.';

    /** Pořadí segmentu stálé paměti v prefixu ({@see standingMemoryOf()}): za ústavou, režimem a firmou. */
    private const int STANDING_SEGMENT = 3;

    public function __construct(
        private TurnModes $modes,
        private TurnTools $tools,
        private AssistantPersonas $personas,
        private ToneBrief $tone,
        private MemoryRecall $memory,
        private MemoryBriefs $briefs,
        private ToolMemory $toolMemory,
    ) {}

    /**
     * Čte ve firmě tahu ve vlastní transakci. Volá se mimo transakci: režim, který pro kontext potřebuje síť, si ji
     * zavolá před ní ({@see PreparesContext}).
     */
    public function build(AssistantTurn $turn, TurnSubject $subject, TurnInputs $inputs): Prompt
    {
        $mode = $this->modes->of($turn->mode);
        $context = $mode instanceof PreparesContext ? $mode->prepareContext($turn, $inputs) : fn (): ModeContext => $mode->context($turn, $inputs);

        return CompanyContext::run($turn->companyId, fn (): Prompt => $this->prompt($mode, $context(), $turn, $subject, $inputs));
    }

    private function prompt(TurnMode $mode, ModeContext $context, AssistantTurn $turn, TurnSubject $subject, TurnInputs $inputs): Prompt
    {
        $standing = $this->memory->standing($turn);
        [$system, $annotations] = $this->subject($context, $turn, $subject, $inputs, $mode, $standing);

        return new Prompt(
            system: $system,
            messages: [$this->inputs($inputs)],
            purpose: Prompt::PURPOSE_TURN,
            tools: array_map(fn (TurnTool $tool) => $tool->definition(), $this->tools->forTurn($turn)),
            effort: $this->modes->effortOf($turn->mode),
            thinking: $this->modes->thinkingOf($turn->mode),
            parallelToolCalls: $mode->parallelToolCalls(),
            stablePrefix: [
                PrefixSegment::short(self::constitution()),
                PrefixSegment::short($this->modeLayer($mode)),
                PrefixSegment::long($this->company($context, $turn, $mode->actor($turn)->id)),
                ...$this->standingMemory($turn, $standing),
            ],
            mode: $mode->name(),
            annotations: $annotations->encode(),
        );
    }

    /**
     * Stálá paměť Báry, jak ji rozhovor `$prompt` nese v prefixu (#1717: opora částky v odpovědi řemeslníkovi podle
     * toho, co tah opravdu viděl); prázdná, když segment chybí.
     */
    public static function standingMemoryOf(Prompt $prompt): string
    {
        return $prompt->stablePrefix[self::STANDING_SEGMENT]->text ?? '';
    }

    /**
     * Vrstva 6: vstupy v obalu jako zpráva uživatele. Stejně na začátku tahu i pro to, co přišlo
     * za jeho běhu (#844). Časy v pásmu firmy z `CompanyContext::run()` volajícího (#663).
     */
    public function inputs(TurnInputs $inputs): Message
    {
        return Message::user($inputs->envelopeJson());
    }

    /**
     * Verze agenta tahu (`assistant_turns.agent_version`, návrh §1.2): otisk vrstev 1–3, které
     * jsou pro všechny firmy stejné a mění se jen s kódem.
     */
    public function agentVersion(AssistantMode $mode): string
    {
        $definitions = array_map(fn (Tool $tool) => [$tool->name, $tool->description, $tool->parametersSchema, $tool->strict], $this->definitions($mode));

        return AgentVersion::of([self::constitution(), $this->modeLayer($this->modes->of($mode)), $definitions]);
    }

    /**
     * Výsledky nástrojů jedné odpovědi modelu jako další zpráva rozhovoru; poslední výsledek nese
     * i připomínku rady režimu po {@see TurnMode::toolCallAdvice()} voláních a připomínku zápisu
     * ({@see ToolCallTally::$notesBehind}) a větu, že se odpověď `$reply` useknula a nedopsané volání se neprovedlo
     * ({@see UnfinishedReply::cutNotice()}, #1712). Zpráva s výsledky smí nést jen výsledky (tvar rozhovoru,
     * {@see Prompt}), proto jsou poznámkou výsledku ({@see ToolResult::CORE}). Obnovený tah ji složí stejně: počet
     * dávají kroky tahu, důvod zastavení záznam volání.
     */
    public function toolResults(TurnMode $mode, ToolCallTally $tally, Reply $reply, ToolResult ...$results): Message
    {
        $last = array_pop($results) ?? throw new LogicException('Odpověď modelu bez výsledků nástrojů.');
        $advice = $mode->toolCallAdvice();
        // Text rady dává režim: zákazník dokončuje odpovědí, Hlídač rozhodnutím.
        $notes = array_filter([
            $advice !== null && $tally->calls >= $advice ? $mode->toolCallReminder($tally->calls) : '',
            $tally->notesBehind === null ? '' : sprintf(self::NOTES_BEHIND, $tally->notesBehind),
            UnfinishedReply::cutNotice($reply) ?? '',
        ], fn (string $note) => $note !== '');

        return Message::toolResults(...[...$results, $notes === [] ? $last : $last->withNote(ToolResult::CORE, implode(' ', $notes))]);
    }

    /**
     * @return list<Tool>
     */
    private function definitions(AssistantMode $mode): array
    {
        return array_map(fn (TurnTool $tool) => $tool->definition(), $this->tools->forMode($mode));
    }

    /** Vrstva 3: instrukce režimu a jeho rada k počtu volání nástrojů, když ji má. */
    private function modeLayer(TurnMode $mode): string
    {
        $answerTool = $mode->answerTool();
        $notice = $mode->toolCallNotice();

        return $notice === ''
            ? rtrim($mode->instructions())
            : rtrim($mode->instructions())."\n".$notice.($answerTool === null ? '' : sprintf(self::ANSWER_TOOL, $answerTool));
    }

    private function company(ModeContext $context, AssistantTurn $turn, ?string $userId): string
    {
        $company = Company::query()->findOrFail($turn->companyId);

        return implode("\n\n", [$this->companyBrief($company, $userId), $this->tone->company($turn->startedAt), ...$context->company]);
    }

    /**
     * Co má Bára před posluchačem tahu v hlavě pořád, jako poslední segment prefixu; když nic,
     * segment chybí. Prefix tím má nejvýš čtyři segmenty, tolik, kolik má Anthropic breakpointů
     * cache: pátý by breakpoint sebral ústavě. Paměť zákazníka patří do vrstvy 5, nese ji subjekt.
     *
     * @return list<PrefixSegment>
     */
    private function standingMemory(AssistantTurn $turn, Recollection $standing): array
    {
        $brief = $this->briefs->of($turn->companyId, $standing);

        return $brief === null ? [] : [PrefixSegment::short($brief)];
    }

    /**
     * Vrstva 5: dohoda o tónu jen pro člověka subjektu, když nějaká platí, pokyny režimu (věta o začátku
     * odpovědi) a pak subjekt. Pokyny stojí před popisem subjektu, který je data (review #449). Za subjektem
     * jsou data režimu: myslící tah tam má složku, kdo to je, co je otevřené a co se dělo, než se
     * rozhodne, jestli se ozvat (#1146). Subjekt, který zmizel, sem nedojde: tah skončí
     * dřív bez vstupů (zdroj podnětů `CueSource`). Části režimu se sestaví v {@see build()} jako první,
     * před popisem subjektu: zmizí-li subjekt těsně mezi tím, nenajde ho (404) už složka, pokus tahu
     * spadne a další skončí bez vstupů. Hned za popisem subjektu je paměť nástrojů, když nějaká je: stejně
     * pro všechny subjekty, za poslední hranicí cache, takže stabilní prefix se nemění.
     *
     * @return array{string, ContextAnnotations}
     */
    private function subject(ModeContext $context, AssistantTurn $turn, TurnSubject $subject, TurnInputs $inputs, TurnMode $mode, Recollection $standing): array
    {
        $block = $this->toolMemory->for($turn, $mode);
        $tone = array_filter([$this->tone->person($inputs->personId, $turn->startedAt)], 'is_string');
        $description = $subject->describe($turn, $inputs);
        if (is_string($description)) {
            $description = new SubjectDescription($description);
        }
        $memory = array_filter([$block?->text], 'is_string');
        $system = implode("\n\n", [...$tone, ...$context->beforeSubject, $description->text, ...$memory, ...$context->afterSubject]);

        return [$system, new ContextAnnotations($block->records ?? [], $description->parts, array_map(fn (Recalled $recalled): string => $recalled->id, $standing->items))];
    }

    /** Firma, obor, region a persona parťáka, jak je zná každé volání parťáka za firmu (tah i věta o změnách, #461, #571, #585). */
    public function companyBrief(Company $company, ?string $userId = null): string
    {
        $facts = [...CompanyLine::lines($company->name), ...self::tradeLines(TradesmanProfile::of($company))];

        return ($facts === [] ? '' : implode("\n", $facts)."\n\n").PersonaBrief::of($this->persona($company->id, $userId));
    }

    /**
     * Persona firmy; když tah vede člen (`$userId`, #1646), oslovuje ho podle jeho členství, ne podle vlastníka firmy.
     * Čte v kontextu firmy z `CompanyContext::run()` volajícího.
     */
    private function persona(string $companyId, ?string $userId): AssistantPersona
    {
        $persona = $this->personas->of($companyId);
        $address = Membership::addressOf($userId);

        return $address === null ? $persona : $persona->addressing($address);
    }

    /**
     * Obor a region jako data, každý na vlastním řádku (#571). Chybějící údaj se vynechá, takže si
     * model nemá co domýšlet a firma bez údajů má text beze změny. Jméno sem nepatří: je jiné podle
     * účtu a rozbilo by prefix sdílený ve firmě, dodává ho subjekt (vrstva 5).
     *
     * @return list<string>
     */
    private static function tradeLines(TradesmanProfile $profile): array
    {
        $lines = [];
        foreach (['Obor' => $profile->trade, 'Region' => $profile->region] as $label => $value) {
            if ($value !== null) {
                $lines[] = "{$label}: {$value}";
            }
        }

        return $lines;
    }

    /** Vrstva 2: sdílený systém parťáka pro všechny režimy a firmy. */
    public static function constitution(): string
    {
        return (string) file_get_contents(__DIR__.'/constitution.md');
    }
}

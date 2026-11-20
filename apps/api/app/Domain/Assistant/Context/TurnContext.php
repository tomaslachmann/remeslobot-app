<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Ai\Message;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Modes\ModeContext;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Profile\TradesmanProfile;
use LogicException;

/**
 * Kontext tahu ve vrstvách 1–6 (návrh §1.2): deterministicky z režimu, firmy, subjektu a vstupů.
 *
 * 1. nástroje režimu ve stabilním pořadí; 2. sdílený systém (`constitution.md`); 3. instrukce
 * režimu a počet volání nástrojů v tahu ze stropu režimu; 4. firma, obor a region ({@see TradesmanProfile}), persona parťáka ({@see PersonaBrief}),
 * tón firmy k zákazníkovi ({@see ToneBrief}) a za nimi, co přidá režim (scénář, {@see TurnMode::context()}); 5. subjekt
 * ({@see TurnSubject::describe()}) a před ním tón jen pro jeho člověka, vždy jako první, a za tónem pokyny režimu
 * (věta o začátku odpovědi, `ModeContext::$beforeSubject`), za ním data režimu (složka myslícího tahu, {@see Dossier}); 6. vstupy v obalu `{source, received_at, body}`, podnět ve vlastním obalu. Vrstvy 2–4
 * jsou stabilní prefix, 5 proměnná část systému, 6 první zpráva rozhovoru. Obnovený tah kontext
 * neskládá znovu, bere ho ze záznamu volání modelu.
 *
 * Za firmou stojí v prefixu ještě to, co má Bára v hlavě pořád ({@see MemoryBrief}, #915): vlastní
 * segment, protože segment firmy sdílí všechny účty firmy a paměť je jiná podle posluchače.
 */
final readonly class TurnContext
{
    /**
     * Kolik volání nástrojů tah má a kolik po každé odpovědi zbývá (#399: „nesmí se ztratit“,
     * rozhodnutí manažera): čísla dává {@see TurnMode::toolCallLimit()} a kroky tahu, ne text.
     * Po posledním volání tah končí bez dalšího volání modelu, proto model musí s počtem počítat.
     * Nástroj na odpověď ({@see TurnMode::answerTool()}) stojí mimo strop, větu o něm má jen režim, který ho má.
     */
    private const string TOOL_CALLS = 'Na tento tah máš nejvýš %d volání nástrojů. Po posledním tah skončí a co se do nich nevejde, se ztratí.';

    private const string ANSWER_TOOL = ' Odpověď přes %s se do nich nepočítá a místo na ni máš vždycky, i po posledním.';

    private const string REMAINING = 'V tomto tahu ti zbývá volání nástrojů: %d.';

    private const string SOFT_TOOL_CALLS = 'Obvykle ti na tah stačí %d volání nástrojů. Žádná informace se nezamlčí a nic se ti nezakazuje, po nich ale výsledky nástrojů připomínají, ať konverzaci dokončíš odpovědí. Při %d voláních tah skončí jako zacyklený a co se do nich nevejde, se ztratí.';

    private const string SOFT_REMAINING = 'V tomto tahu máš za sebou %d volání nástrojů, obvyklých je %d, do pojistky zbývá %d (po ní tah skončí předáním řemeslníkovi). Dokonči konverzaci: odpověz zákazníkovi, a když něco ještě nevíš, řekni mu to. Nástroje dál fungují a vrací všechna data; zavolej další jen tehdy, když bez něj nejde odpovědět správně.';

    /** Poznámky tahu ({@see ToolCallTally::$notesBehind}) se píšou až po ostatních nástrojích (#1197). */
    public const string NOTES_BEHIND = 'Zápis přes %s ještě nemá poslední kroky tahu. Je to paměť pro řemeslníka i pro další tah: když se ho jejich výsledky týkají, přepiš ho před odpovědí.';

    public function __construct(
        private TurnModes $modes,
        private TurnTools $tools,
        private AssistantPersonas $personas,
        private ToneBrief $tone,
        private MemoryRecall $memory,
        private MemoryBriefs $briefs,
    ) {}

    /** Čte ve firmě tahu z `CompanyContext::run()` volajícího. */
    public function build(AssistantTurn $turn, TurnSubject $subject, TurnInputs $inputs): Prompt
    {
        $mode = $this->modes->of($turn->mode);
        $context = $mode->context($turn, $inputs);

        return new Prompt(
            system: $this->subject($context, $turn, $subject, $inputs),
            messages: [$this->inputs($inputs)],
            purpose: Prompt::PURPOSE_TURN,
            tools: $this->definitions($turn->mode),
            effort: $this->modes->effortOf($turn->mode),
            thinking: $this->modes->thinkingOf($turn->mode),
            parallelToolCalls: $mode->parallelToolCalls(),
            stablePrefix: [
                PrefixSegment::short(self::constitution()),
                PrefixSegment::short($this->modeLayer($mode)),
                PrefixSegment::long($this->company($context, $turn)),
                ...$this->standingMemory($turn),
            ],
            mode: $mode->name(),
        );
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
     * i to, kolik volání nástrojů v tahu zbývá (#399). Zpráva s výsledky smí nést jen výsledky
     * (tvar rozhovoru, {@see Prompt}), proto je počet v textu výsledku. Obnovený tah ji složí
     * stejně: počet dávají kroky tahu.
     */
    public function toolResults(TurnMode $mode, ToolCallTally $tally, ToolResult ...$results): Message
    {
        $last = array_pop($results) ?? throw new LogicException('Odpověď modelu bez výsledků nástrojů.');
        $advice = $mode->toolCallAdvice();
        $remaining = $advice !== null && $tally->calls >= $advice
            ? sprintf(self::SOFT_REMAINING, $tally->calls, $advice, max(0, $mode->toolCallLimit() - $tally->calls))
            : sprintf(self::REMAINING, max(0, $mode->toolCallLimit() - $tally->calls));
        $remaining .= $tally->notesBehind === null ? '' : ' '.sprintf(self::NOTES_BEHIND, $tally->notesBehind);

        return Message::toolResults(...[...$results, new ToolResult($last->toolCallId, "{$last->content}\n\n{$remaining}", $last->isError)]);
    }

    /**
     * @return list<Tool>
     */
    private function definitions(AssistantMode $mode): array
    {
        return array_map(fn (TurnTool $tool) => $tool->definition(), $this->tools->forMode($mode));
    }

    /** Vrstva 3: instrukce režimu a počet volání nástrojů v tahu. */
    private function modeLayer(TurnMode $mode): string
    {
        $answerTool = $mode->answerTool();

        $advice = $mode->toolCallAdvice();
        $calls = $advice === null
            ? sprintf(self::TOOL_CALLS, $mode->toolCallLimit())
            : sprintf(self::SOFT_TOOL_CALLS, $advice, $mode->toolCallLimit());

        return rtrim($mode->instructions())."\n".$calls.($answerTool === null ? '' : sprintf(self::ANSWER_TOOL, $answerTool));
    }

    private function company(ModeContext $context, AssistantTurn $turn): string
    {
        $company = Company::query()->findOrFail($turn->companyId);

        return implode("\n\n", [$this->companyBrief($company), $this->tone->company($turn->startedAt), ...$context->company]);
    }

    /**
     * Co má Bára před posluchačem tahu v hlavě pořád, jako poslední segment prefixu; když nic,
     * segment chybí. Prefix tím má nejvýš čtyři segmenty, tolik, kolik má Anthropic breakpointů
     * cache: pátý by breakpoint sebral ústavě. Paměť zákazníka patří do vrstvy 5, nese ji subjekt.
     *
     * @return list<PrefixSegment>
     */
    private function standingMemory(AssistantTurn $turn): array
    {
        $brief = $this->briefs->of($turn->companyId, $this->memory->standing($turn));

        return $brief === null ? [] : [PrefixSegment::short($brief)];
    }

    /**
     * Vrstva 5: dohoda o tónu jen pro člověka subjektu, když nějaká platí, pokyny režimu (věta o začátku
     * odpovědi) a pak subjekt. Pokyny stojí před popisem subjektu, který je data (review #449). Za subjektem
     * jsou data režimu: myslící tah tam má složku, kdo to je, co je otevřené a co se dělo, než se
     * rozhodne, jestli se ozvat (#1146). Subjekt, který zmizel, sem nedojde: tah skončí
     * dřív bez vstupů (zdroj podnětů `CueSource`). Části režimu se sestaví v {@see build()} jako první,
     * před popisem subjektu: zmizí-li subjekt těsně mezi tím, nenajde ho (404) už složka, pokus tahu
     * spadne a další skončí bez vstupů.
     */
    private function subject(ModeContext $context, AssistantTurn $turn, TurnSubject $subject, TurnInputs $inputs): string
    {
        $tone = array_filter([$this->tone->person($inputs->personId, $turn->startedAt)], 'is_string');

        return implode("\n\n", [...$tone, ...$context->beforeSubject, $subject->describe($turn, $inputs), ...$context->afterSubject]);
    }

    /** Firma, obor, region a persona parťáka, jak je zná každé volání parťáka za firmu (tah i věta o změnách, #461, #571, #585). */
    public function companyBrief(Company $company): string
    {
        $facts = [...CompanyLine::lines($company->name), ...self::tradeLines(TradesmanProfile::of($company))];

        return ($facts === [] ? '' : implode("\n", $facts)."\n\n").PersonaBrief::of($this->personas->of($company->id));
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

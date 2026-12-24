<?php

namespace App\Domain\Assistant\Tools\AskForDecision;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\PersonaBrief;
use App\Domain\Assistant\Modes\AsksInAnswer;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\AskForDecision\InAnswer\AskedCards;
use App\Domain\Assistant\Tools\AskForDecision\InAnswer\QuestionInAnswer;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\TextQuestion\TextQuestion;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanQuestionTool;
use App\Domain\Proposals\Actions\RaiseProposal;

/**
 * Otázka v rozhovoru s řemeslníkem `ask_for_decision(question, options)` (#715): parťák se ho zeptá
 * jako člověk, který pro něj pracuje, když potřebuje jeho rozhodnutí a stačí, aby vybral odpověď. Bez řeči
 * o zákazníkovi a bez odkazů na čekající otázky; ty patří do rozhovoru se zákazníkem (`ask_tradesman`).
 *
 * Režim řemeslníka a zákazníka nástroje nesdílejí (zakladatel, #707; hlídá `ToolModeSidesTest`).
 *
 * Ptá se jím i Hlídač (#1157): myšlení mluví s řemeslníkem, ne se zákazníkem, a otázka jde bez schválení
 * (třída rizika je založení návrhu). Čekající otázky Hlídač nevidí, odkazy na ně nemá ani tady.
 * Odpověď na otázku z myšlení založí podnět (#1178) a další myšlení ji má ve složce, takže i tam platí {@see self::ASKED}.
 *
 * Kartu zakládá jen tam, kde v rozhovoru nikdo není (myšlení). V rozhovoru s řemeslníkem ({@see AsksInAnswer}) je otázka
 * součást odpovědi Báry s možnostmi k ťuknutí a nic nečeká ({@see QuestionInAnswer}, #1816, ADR 0049 zásada 8).
 */
final readonly class AskForDecisionTool implements TradesmanQuestionTool
{
    public const string NAME = 'ask_for_decision';

    /**
     * TODO(#707): k ladění s promptfoo. „Každé rozhodnutí je samostatná otázka“ proti sdílenému textu
     * možností (otázka na víc rozhodnutí je bez možností) a nepovinné `options` proti slibu možností.
     * Popis sdílí rozhovor s řemeslníkem i myšlení. Kdy otázku položit a kdy napsat rovnou do odpovědi, říkají
     * instrukce režimu (v myšlení text mimo nástroje nikdo nečte). Odpověď přijde i tam, v dalším myšlení (#1178).
     */
    private const string DESCRIPTION = 'Zeptej se řemeslníka, když potřebuješ jeho rozhodnutí nebo ať vybere z možností; jeho odpověď ti přijde jako další vstup. '
        .'Každé rozhodnutí je samostatná otázka.';

    /** Oslovení a rod jsou data vrstvy 4 ({@see PersonaBrief}), popis se na ně jen odvolává (#398). */
    private const string QUESTION_DESCRIPTION = 'Otázka pro řemeslníka, krátce a přímo, jako když se ho ptáš osobně. '
        .'Oslovuješ ho a o sobě mluvíš, jak stojí v části „'.PersonaBrief::HEADING.'“.';

    /**
     * Čekající věci, na které se otázka ptá (ADR 0049, dodatek): fakt pro `CardInReach`, že je Bára řemeslníkovi předložila,
     * takže jeho odpověď na ně půjde zapsat. Jen v rozhovoru s řemeslníkem; myšlení čekající věci nevidí a pole nepoužije.
     * TODO(#746): text pro model bez evalu.
     */
    private const string CARDS_DESCRIPTION = 'Jen když se ptáš na věc, která na něj už čeká (open_proposals), nebo mu ji připomínáš: její id, u otázky „kterou myslíš“ id všech, mezi kterými vybírá. Jeho odpověď pak zapíšeš přes answer_card.';

    /** Některé id z `proposal_ids` mezi čekajícími věcmi není. */
    public const string NOT_WAITING = 'Otázka se nepoložila: některé id v proposal_ids nepatří věci, která na něj čeká. Vezmi id z open_proposals, nebo se zeptej bez nich.';

    /** Výsledek pro model: odpověď ještě nemá, tak s ní nepočítá. */
    public const string ASKED = 'Otázka je položená. Odpověď ještě nemáš, tak s ní zatím nepočítej; přijde jako další vstup.';

    public function __construct(private TextQuestion $question, private QuestionInAnswer $inAnswer, private TurnModes $modes, private AskedCards $cards) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{'.TextQuestion::properties(self::QUESTION_DESCRIPTION)
            .',"proposal_ids":{"type":"array","maxItems":'.TextQuestion::MAX_OPTIONS.',"items":{"type":"string"},"description":"'.self::CARDS_DESCRIPTION.'"}},"required":["question","topic_kind"]}');
    }

    public function riskType(): string
    {
        return RaiseProposal::class;
    }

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
        return [AssistantMode::Tradesman, AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        if (! $this->modes->of($run->turn->mode) instanceof AsksInAnswer) {
            return $this->question->ask($call, $run, self::ASKED);
        }

        // Na co se otázka ptá, se z kroku nečte: nese to záznam odpovědi, se kterou otázka doopravdy odešla ({@see QuestionInAnswer::of()}).
        return $this->cards->waiting($call, $run) === null ? ToolOutcome::error(self::NOT_WAITING)->inAnswer() : $this->inAnswer->ask($call, $run);
    }
}

<?php

namespace App\Domain\Assistant\Tools\AskForDecision;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\PersonaBrief;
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
 * Rozhodnutí, o kterém už rozhoduje karta subjektu (termín z tahu zákazníka, předání), se druhou otázkou nezakládá:
 * výsledek ukáže kartu ({@see OpenDecisionCards}, #1181).
 * TODO(#1178): odpověď na otázku z myšlení zatím nový tah Hlídače nebudí; až ji podnět přinese, platí i {@see self::ASKED}.
 */
final readonly class AskForDecisionTool implements TradesmanQuestionTool
{
    public const string NAME = 'ask_for_decision';

    /**
     * TODO(#707): k ladění s promptfoo. „Každé rozhodnutí je samostatná otázka“ proti sdílenému textu
     * možností (otázka na víc rozhodnutí je bez možností) a nepovinné `options` proti slibu možností.
     * TODO(#1178): popis sdílí rozhovor s řemeslníkem i myšlení. V myšlení „napiš rovnou do odpovědi“ neplatí
     * (text mimo nástroje nikdo nečte, vyvažují to instrukce Hlídače) a odpověď zatím jako další vstup nepřijde.
     */
    private const string DESCRIPTION = 'Zeptej se řemeslníka, když potřebuješ jeho rozhodnutí; jeho odpověď ti přijde jako další vstup. '
        .'Obyčejný doplňující dotaz napiš rovnou do odpovědi. '
        .'Každé rozhodnutí je samostatná otázka.';

    /** Oslovení a rod jsou data vrstvy 4 ({@see PersonaBrief}), popis se na ně jen odvolává (#398). */
    private const string QUESTION_DESCRIPTION = 'Otázka pro řemeslníka, krátce a přímo, jako když se ho ptáš osobně. '
        .'Oslovuješ ho a o sobě mluvíš, jak stojí v části „'.PersonaBrief::HEADING.'“.';

    /** Výsledek pro model: odpověď ještě nemá, tak s ní nepočítá. */
    public const string ASKED = 'Otázka je položená. Odpověď ještě nemáš, tak s ní zatím nepočítej; přijde jako další vstup.';

    public function __construct(private TextQuestion $question, private OpenDecisionCards $cards) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{'.TextQuestion::properties(self::QUESTION_DESCRIPTION).'},"required":["question"]}');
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
        $deciding = $this->cards->refusal($run->turn);
        if ($deciding !== null) {
            return ToolOutcome::error($deciding);
        }

        return $this->question->ask($call, $run, self::ASKED);
    }
}

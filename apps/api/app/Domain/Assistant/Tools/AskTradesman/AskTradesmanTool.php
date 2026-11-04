<?php

namespace App\Domain\Assistant\Tools\AskTradesman;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\AsksTradesman;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Types\Question\Contents\Text\TextContent;

/**
 * Otázka řemeslníkovi `ask_tradesman(question, options)` (návrh §1.4, #345, #226): z volání vznikne
 * otázka větou parťáka (`{"kind": "text", "text", "options"?}`) k subjektu tahu přes
 * {@see TurnQuestion}. Subjekt dává tah, nikdy argument modelu.
 *
 * Třída nástroje je „otázka řemeslníkovi“ z §1.4 ({@see AsksTradesman}), ne `write_internal`
 * (rozhodnutí manažera k #379 S5): otázka nic neslibuje zákazníkovi ani nemění data mimo návrhy, proto je ve všech režimech,
 * kde ji návrh má (řemeslník, zákazník, telefon, Hlídač). V zákaznických režimech zákazník dostane
 * „ozvu se“; kritérium „jediný `write_internal`: `note_from_customer`“ platí dál.
 *
 * Meze vstupu (review #379 S2): obsah otázky v zákaznických režimech řídí i zákazník, takže délku
 * a počet hlídá schéma. Otázka je jedna věta na displeji telefonu (≤ 500 znaků), možnosti jsou
 * tlačítka odpovědi (≤ 6, aby se vešly na obrazovku bez posouvání, každá ≤ 80 znaků, nejvýš dva
 * řádky tlačítka). Schéma není strict, takže meze ověří brána (krok `tool_input`) a do rozpočtu
 * strict schémat se nepočítají.
 *
 * TODO(#217): případ v eval sadě (trajektorie volání `ask_tradesman`), až runner trajektorie umí.
 * TODO(#226): pojistka proti opakování téže otázky (`group_key`) v kódu, ne v modelu.
 */
final readonly class AskTradesmanTool implements AsksTradesman
{
    public const string NAME = 'ask_tradesman';

    public const int MAX_QUESTION_LENGTH = 500;

    public const int MAX_OPTIONS = 6;

    public const int MAX_OPTION_LENGTH = 80;

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"question":{"type":"string","maxLength":'.self::MAX_QUESTION_LENGTH.',"description":"Otázka pro řemeslníka, jednou větou."},'
        .'"options":{"type":"array","maxItems":'.self::MAX_OPTIONS.',"items":{"type":"string","maxLength":'.self::MAX_OPTION_LENGTH.'},"description":"Možné odpovědi, ze kterých řemeslník vybere; řemeslník smí odpovědět i vlastními slovy."}'
        .'},"required":["question"]}';

    /** Instruktivní výsledek pro model (návrh §1.3): odpověď nemá, nic na ní závislé neslibuje. */
    public const string ASKED = 'Otázka čeká na řemeslníka. Odpověď zatím nemáš; nic, co na ní závisí, neslibuj.';

    public function __construct(private TurnQuestion $question) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, 'Položí otázku řemeslníkovi, třeba s možnostmi odpovědi. Použij, když bez jeho rozhodnutí nemůžeš pokračovat.', self::SCHEMA);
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
        return [AssistantMode::Tradesman, AssistantMode::Customer, AssistantMode::Phone, AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $options = $call->input['options'] ?? [];
        $content = ['kind' => TextContent::NAME, 'text' => $call->input['question'] ?? null, ...($options === [] ? [] : ['options' => $options])];

        return $this->question->ask($call, $run, $content, self::ASKED);
    }
}

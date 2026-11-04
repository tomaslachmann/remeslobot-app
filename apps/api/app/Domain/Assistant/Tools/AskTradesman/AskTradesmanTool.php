<?php

namespace App\Domain\Assistant\Tools\AskTradesman;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\PersonaBrief;
use App\Domain\Assistant\Context\TurnContext;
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
 * Popis nástroje nese pravidla otázky (#398, #399): různá rozhodnutí jsou samostatné otázky
 * (#345 Q1, bez pevného počtu v kódu), související dotazy smí sloučit a žádný se neztratí;
 * možnosti jsou odpovědi řemeslníka v 1. osobě na celou otázku, místo kombinací otázka bez možností.
 *
 * TODO(#217): případy v eval sadě, až runner trajektorie umí: „Můžete mi při výměně kotle odvézt
 * i ten starý?“ → otázka řemeslníkovi tyká, parťák mluví ve svém rodě a možnosti jsou odpovědi
 * řemeslníka v 1. osobě (soudce, #398); „odvezete kotel? a můžu platit kartou?“ → dvě otázky,
 * každá s vlastními možnostmi, pass^3 (#399); zpráva se 6 dotazy (víc, než je volání v tahu) →
 * žádný dotaz se neztratí: každý je v některé otázce, žádné kombinace možností, pass^3 (#399).
 * TODO(#226): pojistka proti opakování téže otázky (`group_key`) v kódu, ne v modelu.
 */
final readonly class AskTradesmanTool implements AsksTradesman
{
    public const string NAME = 'ask_tradesman';

    public const int MAX_QUESTION_LENGTH = 500;

    public const int MAX_OPTIONS = 6;

    public const int MAX_OPTION_LENGTH = 80;

    /**
     * Pravidla otázky (#399; zakladatel: „může otázky logicky slučovat, ale nesmí se ztratit“):
     * různá rozhodnutí zvlášť (#345 Q1), související dotazy smí sloučit, žádný dotaz se neztratí.
     * Kolik volání v tahu má a kolik zbývá, dává modelu kontext tahu ({@see TurnContext}), ne číslo v popisu.
     */
    private const string DESCRIPTION = 'Položí řemeslníkovi otázku, když bez jeho rozhodnutí nemůžeš pokračovat. '
        .'Žádný dotaz zákazníka, na který potřebuješ řemeslníka, se nesmí ztratit: polož na něj otázku. '
        .'Různá rozhodnutí polož jako samostatné otázky, jednu po druhé, i když přišla v jedné zprávě '
        .'(třeba termín a platba kartou jsou dvě otázky). Do jedné otázky smíš sloučit jen dotazy na tutéž věc '
        .'(třeba montáž a cenu té montáže), nebo zbylé dotazy, když by se samostatné otázky nevešly do volání nástrojů, která v tahu máš. '
        .'Kombinace odpovědí na různé dotazy nejsou možnosti: takovou otázku polož bez možností.';

    /** Oslovení a rod jsou data vrstvy 4 ({@see PersonaBrief}), popis se na ně jen odvolává (#398). */
    private const string QUESTION_DESCRIPTION = 'Otázka pro řemeslníka, stručně. Píšeš ji jemu, ne zákazníkovi: '
        .'oslovuješ ho a o sobě mluvíš, jak stojí v části „'.PersonaBrief::HEADING.'“, ne podle zprávy zákazníka. '
        .'Co zákazník chce, řekni přesně, nic nezamlč ani neposuň. Celou zprávu zákazníka necituj; '
        .'v uvozovkách smíš uvést jen jeho konkrétní slova (částku, termín, název věci).';

    /** Možnosti jsou tlačítka odpovědi řemeslníka (#398, #399). */
    private const string OPTIONS_DESCRIPTION = 'Odpovědi, ze kterých řemeslník vybere ťuknutím. Každá je jeho odpověď v 1. osobě, '
        .'jak by ji řekl on sám (třeba „Ano, ve čtvrtek můžu“, „Ne“), a odpovídá na celou otázku. '
        .'Možnosti nikdy neskládej z odpovědí na různé dotazy (třeba „Ano a kartou“, „Ano a hotově“, „Ne a kartou“): '
        .'otázka na víc rozhodnutí je bez možností. '
        .'Žádná možnost není z tvého pohledu a nežádá po tobě úkon, který nemáš mezi nástroji. '
        .'Řemeslník smí vždy odpovědět i vlastními slovy, proto možnost „jiná odpověď“ nepřidávej.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"question":{"type":"string","maxLength":'.self::MAX_QUESTION_LENGTH.',"description":"'.self::QUESTION_DESCRIPTION.'"},'
        .'"options":{"type":"array","maxItems":'.self::MAX_OPTIONS.',"items":{"type":"string","maxLength":'.self::MAX_OPTION_LENGTH.'},"description":"'.self::OPTIONS_DESCRIPTION.'"}'
        .'},"required":["question"]}';

    /** Instruktivní výsledek pro model (návrh §1.3): odpověď nemá, nic na ní závislé neslibuje. */
    public const string ASKED = 'Otázka čeká na řemeslníka. Odpověď zatím nemáš; nic, co na ní závisí, neslibuj. '
        .'Jestli od řemeslníka potřebuješ ještě jiné rozhodnutí, polož další otázku hned.';

    public function __construct(private TurnQuestion $question) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, self::SCHEMA);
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

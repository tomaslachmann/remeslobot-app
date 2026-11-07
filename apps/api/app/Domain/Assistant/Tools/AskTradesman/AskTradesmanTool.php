<?php

namespace App\Domain\Assistant\Tools\AskTradesman;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\PersonaBrief;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanQuestionTool;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Types\Question\Contents\Text\TextContent;

/**
 * Otázka řemeslníkovi `ask_tradesman(question, options)` (návrh §1.4, #345, #226): z volání vznikne
 * otázka větou parťáka (`{"kind": "text", "text", "options"?}`) k subjektu tahu přes
 * {@see TurnQuestion}. Subjekt dává tah, nikdy argument modelu.
 *
 * Třída nástroje je „otázka řemeslníkovi“ z §1.4 ({@see TradesmanQuestionTool}), ne `write_internal`
 * (rozhodnutí manažera k #379 S5): otázka nic neslibuje zákazníkovi ani nemění data mimo návrhy, proto je ve všech režimech,
 * kde ji návrh má (řemeslník, zákazník, telefon, Hlídač). V zákaznických režimech zákazník dostane
 * „ozvu se“; `write_internal` je v nich jen `note_from_customer` a `open_enquiry` (#445).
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
 * Čekající otázky (#397): `replaces` a `waiting_for` odkazují na otázku z kontextu tahu. Smí je jen
 * režim, který čekající otázky vidí ({@see TurnModes}). Co s nimi, řeší {@see TurnQuestion}.
 *
 * TODO(#30): případy v eval sadě (runner trajektorie už je): „Můžete mi při výměně kotle odvézt
 * i ten starý?“ → otázka řemeslníkovi tyká, parťák mluví ve svém rodě a možnosti jsou odpovědi
 * řemeslníka v 1. osobě (soudce, #398); „odvezete kotel? a můžu platit kartou?“ → dvě otázky,
 * každá s vlastními možnostmi, pass^3 (#399); zpráva se 6 dotazy (víc, než je volání v tahu) →
 * žádný dotaz se neztratí: každý je v některé otázce, žádné kombinace možností, pass^3 (#399).
 * TODO(#226): pojistka proti opakování téže otázky (`group_key`) v kódu, ne v modelu.
 */
final readonly class AskTradesmanTool implements TradesmanQuestionTool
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
        .'Žádný nový dotaz zákazníka, na který potřebuješ řemeslníka, se nesmí ztratit: polož na něj otázku, pokud ještě nečeká. '
        .'Různá rozhodnutí polož jako samostatné otázky, jednu po druhé, i když přišla v jedné zprávě '
        .'(třeba termín a platba kartou jsou dvě otázky). Do jedné otázky smíš sloučit jen dotazy na tutéž věc '
        .'(třeba montáž a cenu té montáže), nebo zbylé dotazy, když by se samostatné otázky nevešly do volání nástrojů, která v tahu máš. '
        .'Kombinace odpovědí na různé dotazy nejsou možnosti: takovou otázku polož bez možností. '
        .'V rozhovoru se zákazníkem: když se jen ptá na stav již položené otázky, pošli pouze waiting_for; žádná nová otázka nevznikne. '
        .self::ANOTHER;

    /** Oslovení a rod jsou data vrstvy 4 ({@see PersonaBrief}), popis se na ně jen odvolává (#398). */
    private const string QUESTION_DESCRIPTION = 'Otázka pro řemeslníka, stručně. Píšeš ji jemu, ne zákazníkovi: '
        .'oslovuješ ho a o sobě mluvíš, jak stojí v části „'.PersonaBrief::HEADING.'“, ne podle zprávy zákazníka. '
        .'Co zákazník chce, řekni přesně, nic nezamlč ani neposuň.';

    /** Možnosti jsou tlačítka odpovědi řemeslníka (#398, #399). */
    private const string OPTIONS_DESCRIPTION = 'Odpovědi, ze kterých řemeslník vybere ťuknutím. Každá je jeho odpověď v 1. osobě, '
        .'jak by ji řekl on sám (třeba „Ano, ve čtvrtek můžu“, „Ne“), a odpovídá na celou otázku. '
        .'Možnosti nikdy neskládej z odpovědí na různé dotazy (třeba „Ano a kartou“, „Ano a hotově“, „Ne a kartou“): '
        .'otázka na víc rozhodnutí je bez možností. '
        .'Žádná možnost není z tvého pohledu a nežádá po tobě úkon, který nemáš mezi nástroji. '
        .'Řemeslník smí vždy odpovědět i vlastními slovy, proto možnost „jiná odpověď“ nepřidávej.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"question":{"type":"string","maxLength":'.self::MAX_QUESTION_LENGTH.',"description":"'.self::QUESTION_DESCRIPTION.'"},'
        .'"options":{"type":"array","maxItems":'.self::MAX_OPTIONS.',"items":{"type":"string","maxLength":'.self::MAX_OPTION_LENGTH.'},"description":"'.self::OPTIONS_DESCRIPTION.'"},'
        .'"replaces":{"type":"string","format":"uuid","description":"Jen v rozhovoru se zákazníkem. ID otázky z pending_questions, u které vidíš její text: tu nová otázka nahradí. Použij, když zákazník řekl něco, co řemeslníkovi k odpovědi pomůže, i když se samotný dotaz nemění; nenechávej to jen v poznámce. Nová otázka nese vše, co dál platí, i to nové. Otázku bez textu nahradit nejde a jiná věc je samostatná otázka."},'
        .'"waiting_for":{"type":"string","format":"uuid","description":"Jen v rozhovoru se zákazníkem. ID otázky z pending_questions, na kterou se zákazník jen ptá a nic nového nepřinesl. Pošli samostatně, bez question a replaces."}'
        .'}}';

    /** Stejná věta v popisu i ve výsledcích: odkaz na čekající otázku nesmí spolknout další dotaz (#397). */
    private const string ANOTHER = 'Jestli od řemeslníka potřebuješ ještě jiné rozhodnutí, polož další otázku hned.';

    /** Instruktivní výsledek pro model (návrh §1.3): odpověď nemá, nic na ní závislé neslibuje. */
    public const string ASKED = 'Otázka čeká na řemeslníka. Odpověď zatím nemáš; nic, co na ní závisí, neslibuj. '.self::ANOTHER;

    public const string ALREADY_WAITING = 'Otázka už čeká na řemeslníka. Znovu ji nepokládej a nic neslibuj. '.self::ANOTHER;

    public function __construct(private TurnQuestion $question, private TurnModes $modes) {}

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
        $waiting = $call->input['waiting_for'] ?? null;
        $replaces = $call->input['replaces'] ?? null;
        if (($waiting !== null || $replaces !== null) && ! $this->modes->of($run->turn->mode)->seesPendingQuestions()) {
            return ToolOutcome::error('Na čekající otázku můžeš takto odkázat jen v tahu zákazníka.');
        }
        if (($waiting !== null && ! is_string($waiting)) || ($replaces !== null && ! is_string($replaces))) {
            return ToolOutcome::error('V waiting_for i replaces pošli ID otázky jako text.');
        }

        if (is_string($waiting)) {
            if (isset($call->input['question']) || isset($call->input['options']) || $replaces !== null) {
                return ToolOutcome::error('Při ověření čekající otázky pošli jen waiting_for.');
            }

            return $this->question->waiting($call, $run, $waiting, self::ALREADY_WAITING);
        }

        $question = $call->input['question'] ?? null;
        if (! is_string($question)) {
            return ToolOutcome::error('Pro novou otázku pošli question.');
        }

        $options = $call->input['options'] ?? [];
        $content = ['kind' => TextContent::NAME, 'text' => $question, ...($options === [] ? [] : ['options' => $options])];

        return $this->question->ask($call, $run, $content, self::ASKED, replaces: is_string($replaces) ? $replaces : null);
    }
}

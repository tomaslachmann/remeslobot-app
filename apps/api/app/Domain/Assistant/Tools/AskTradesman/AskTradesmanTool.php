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
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\HandoffClaim;
use App\Domain\Assistant\Tools\TextQuestion\OneCardPerTopic;
use App\Domain\Assistant\Tools\TextQuestion\TextQuestion;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanQuestionTool;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Units\Money\MoneyInput;

/**
 * Otázka řemeslníkovi z rozhovoru se zákazníkem `ask_tradesman(question, options)` (návrh §1.4, #345,
 * #226): z volání vznikne otázka větou parťáka (`{"kind": "text", "text", "options"?}`) k subjektu
 * tahu přes {@see TextQuestion}. Subjekt dává tah, nikdy argument modelu. V rozhovoru s řemeslníkem
 * má vlastní nástroj `ask_for_decision` (#715).
 *
 * Třída nástroje je „otázka řemeslníkovi“ z §1.4 ({@see TradesmanQuestionTool}), ne `write_internal`
 * (rozhodnutí manažera k #379 S5): otázka nic neslibuje zákazníkovi ani nemění data mimo návrhy, proto je v režimech
 * zákazník a telefon; Hlídač se ptá přes `ask_for_decision` (#1157). V zákaznických režimech zákazník dostane
 * „ozvu se“; `write_internal` je v nich jen `relay_customer_note` a `create_enquiry` (#445).
 *
 * Obsah otázky v zákaznických režimech řídí i zákazník, proto meze délky a počtu hlídá schéma
 * ({@see TextQuestion}).
 *
 * Popis nástroje nese pravidla otázky (#398, #399): různá rozhodnutí jsou samostatné otázky
 * (#345 Q1, bez pevného počtu v kódu), související dotazy smí sloučit a žádný se neztratí;
 * možnosti jsou odpovědi řemeslníka v 1. osobě na celou otázku, místo kombinací otázka bez možností.
 *
 * Opakování téže otázky k témuž subjektu zastaví kód ({@see TurnQuestion}, #226): model dostane důvod ve výsledku.
 * Druhou kartu k témuž tématu rozhodnutí (`topic_kind`) taky ne: výsledek ukáže čekající kartu, i kartu termínu
 * z podržení ({@see OneCardPerTopic}, #1181). Pravidlo i pole sdílí s `ask_for_decision` přes {@see TextQuestion}.
 *
 * Čekající otázky (#397): `replaces` a `waiting_for` odkazují na otázku z kontextu tahu. Smí je jen
 * režim, který čekající otázky vidí ({@see TurnModes}). Co s nimi, řeší {@see TurnQuestion}. Nahradit jde
 * i předání z tvrzení `handoff`: řemeslník pak uvidí textovou otázku s upřesněním místo předání (#221).
 *
 * TODO(#30): případy v eval sadě (runner trajektorie už je): „Můžete mi při výměně kotle odvézt
 * i ten starý?“ → otázka řemeslníkovi tyká, parťák mluví ve svém rodě a možnosti jsou odpovědi
 * řemeslníka v 1. osobě (soudce, #398); „odvezete kotel? a můžu platit kartou?“ → dvě otázky,
 * každá s vlastními možnostmi, pass^3 (#399); zpráva se 6 dotazy (víc, než je volání v tahu) →
 * žádný dotaz se neztratí: každý je v některé otázce, žádné kombinace možností, pass^3 (#399).
 */
final readonly class AskTradesmanTool implements TradesmanQuestionTool
{
    public const string NAME = 'ask_tradesman';

    /**
     * Pravidla otázky (#399; zakladatel: „může otázky logicky slučovat, ale nesmí se ztratit“):
     * různá rozhodnutí zvlášť (#345 Q1), související dotazy smí sloučit, žádný dotaz se neztratí.
     * Radu k počtu volání dává modelu kontext tahu ({@see TurnContext}), ne číslo v popisu.
     */
    private const string DESCRIPTION = 'Položí řemeslníkovi otázku, když nemůžeš pokračovat bez jeho rozhodnutí nebo bez údaje, který jsi v záznamech a nástrojích nenašla. '
        .'Žádný nový dotaz zákazníka, na který potřebuješ řemeslníka, se nesmí ztratit: polož na něj otázku, pokud ještě nečeká. '
        .'Různá rozhodnutí polož jako samostatné otázky, jednu po druhé, i když přišla v jedné zprávě '
        .'(třeba termín a platba kartou jsou dvě otázky). Do jedné otázky smíš sloučit jen dotazy na tutéž věc '
        .'(třeba montáž a cenu té montáže). '
        .'Kombinace odpovědí na různé dotazy nejsou možnosti: takovou otázku polož bez možností. '
        .'Čas, který jsi podržela (hold_appointment), už má u řemeslníka kartu: na tentýž čas se neptej znovu. '
        .'V rozhovoru se zákazníkem: když se jen ptá na stav již položené otázky, pošli pouze waiting_for; žádná nová otázka nevznikne. '
        .self::ANOTHER;

    /** Oslovení a rod jsou data vrstvy 4 ({@see PersonaBrief}), popis se na ně jen odvolává (#398). */
    private const string QUESTION_DESCRIPTION = 'Otázka pro řemeslníka, stručně. Píšeš ji jemu, ne zákazníkovi: '
        .'oslovuješ ho a o sobě mluvíš, jak stojí v části „'.PersonaBrief::HEADING.'“, ne podle zprávy zákazníka. '
        .'Co zákazník chce, řekni přesně, nic nezamlč ani neposuň.';

    /** Odkazy na čekající otázku (#397), jen v rozhovoru se zákazníkem. */
    private const string PENDING_PROPERTIES = '"replaces":{"type":"string","format":"uuid","description":"Jen v rozhovoru se zákazníkem. ID otázky z pending_questions s replaceable: tu nová otázka nahradí a řemeslník uvidí jen ji. Použij, když zákazník řekl něco, co řemeslníkovi k odpovědi pomůže, i když se samotný dotaz nemění; nenechávej to jen v poznámce. Nová otázka nese vše, co dál platí, i to nové; u otázky bez textu (tvoje předání) to vezmi z rozhovoru. Otázku bez replaceable nahradit nejde a jiná věc je samostatná otázka."},'
        .'"waiting_for":{"type":"string","format":"uuid","description":"Jen v rozhovoru se zákazníkem. ID otázky z pending_questions, na kterou se zákazník jen ptá a nic nového nepřinesl. Pošli samostatně, bez question a replaces."}';

    /** Stejná věta v popisu i ve výsledcích: odkaz na čekající otázku nesmí spolknout další dotaz (#397). */
    private const string ANOTHER = 'Jestli od řemeslníka potřebuješ ještě jiné rozhodnutí, polož další otázku hned.';

    /** Instruktivní výsledek pro model (návrh §1.3): odpověď nemá, nic na ní závislé neslibuje. */
    public const string ASKED = 'Otázka čeká na řemeslníka. Odpověď zatím nemáš; nic, co na ní závisí, neslibuj. '.self::ANOTHER;

    public const string ALREADY_WAITING = 'Otázka už čeká na řemeslníka. Znovu ji nepokládej a nic neslibuj. '.self::ANOTHER;

    public function __construct(private TurnQuestion $question, private TextQuestion $text, private TurnModes $modes, private HandoffClaim $handoff) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{'.TextQuestion::properties(self::QUESTION_DESCRIPTION).','.self::discountProperties().','.self::PENDING_PROPERTIES.'}}');
    }

    /** Tytéž údaje jako u tvrzení `handoff`, i nula jako „neřekl“: podle nich kód pozná žádost, na kterou řemeslník už odpověděl (#1819). */
    private static function discountProperties(): string
    {
        return '"requested_discount_bp":{"type":"integer","description":"Jen u topic_kind discount. '.HandoffClaim::DISCOUNT_DESCRIPTION.' Procento napiš i do question."},'
            .MoneyInput::field('requested_discount_amount', 'Jen u topic_kind discount. '.HandoffClaim::AMOUNT_DESCRIPTION.' Částku napiš i do question.').','
            .'"quote_id":{"type":["string","null"],"description":"Jen u topic_kind discount. '.HandoffClaim::QUOTE_DESCRIPTION.'"}';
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
        return [AssistantMode::Customer, AssistantMode::Phone];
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

        return $this->text->ask($call, $run, self::ASKED, is_string($replaces) ? $replaces : null, $this->handoff->requestOf($call->input, $run->turn));
    }
}

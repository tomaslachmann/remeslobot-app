<?php

namespace App\Domain\Assistant\Tools\NoteFromCustomer;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Types\Question\Contents\CustomerNote\CustomerNoteContent;

/**
 * Poznámka od zákazníka `relay_customer_note(text, about_money)` (rozhodnutí manažera G3 k #345, návrh §4.1,
 * K5): v režimech zákazníka parťák nemá `remember`. Z volání vznikne otázka řemeslníkovi se
 * slovy zákazníka a původem „od zákazníka“ ({@see CustomerNoteContent}: Zapamatovat / Zahodit)
 * přes {@see TurnQuestion}, stejný modul otázky jako `ask_tradesman`. Subjekt dává tah, nikdy
 * argument modelu.
 *
 * Třída nástroje je zápis bez dopadu ven (`write_internal`): nemá značku otázky řemeslníkovi,
 * protože parťák na odpověď nečeká (review #379 L3). V režimech zákazníka je v allowlistu zápisu
 * bez dopadu ven (kritérium #345, vedle nové poptávky z #445). Předání poznámka nenahrazuje (#345 Q2).
 *
 * Mez textu (review #379 S2): obsah řídí zákazník, takže délku hlídá schéma, stejně jako otázku
 * `ask_tradesman` (≤ 500 znaků, jedna věta na displeji telefonu). Schéma není strict, mez ověří
 * brána (krok `tool_input`). Mez je mez paměti: co řemeslník potvrdí, si Bára zapamatuje celé
 * ({@see CustomerNoteContent::command()}).
 *
 * Že je poznámka o penězích („platím vždy hotově“), řekne Bára polem `about_money` (#989); kód
 * text nečte (ADR 0041). Příznak jde otázkou až do paměti, kterou pak slyší jen vlastník firmy
 * ({@see MemoryAudience}). Stejně jako u `remember` je poznámka běžná jen s výslovným `false`.
 */
final readonly class NoteFromCustomerTool implements TurnTool
{
    public const string NAME = 'relay_customer_note';

    /** Událost u řemeslníka pro kontrolu odpovědi (#745); text poznámky je od zákazníka a oporou není. */
    public const string REACHED = 'customer_note_delivered';

    public const int MAX_TEXT_LENGTH = RememberMemory::MAX_TEXT_LENGTH;

    private const string DESCRIPTION = 'Předá řemeslníkovi, co si podle zákazníka máš pamatovat '
        .'(třeba „zvonit dvakrát“ nebo „klíče jsou pod rohožkou“). Sám si nic nezapamatuješ: '
        .'řemeslník rozhodne, jestli si to zapamatuješ, nebo to zahodí. '
        .'Co zákazník říká o úhradě faktury, kterou ještě nemá zaplacenou (že už zaplatil, kdy zaplatí, že pošle jen část), poznámka není: '
        .'to předej řemeslníkovi v reply_customer tvrzením handoff s tématem payment a poznámku k tomu neposílej.';

    private const string TEXT_DESCRIPTION = 'Co zákazník řekl, jeho slovy. Nic nepřidávej ani neměň.';

    private const string ABOUT_MONEY_DESCRIPTION = 'true, když jde o peníze: jak zákazník obvykle platí, kolik co stálo. '
        .'Když si to řemeslník nechá zapamatovat, řekneš to pak jen vlastníkovi firmy, kolegům ani zákazníkovi ne. Když váháš, pošli true.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"text":{"type":"string","maxLength":'.self::MAX_TEXT_LENGTH.',"description":"'.self::TEXT_DESCRIPTION.'"},'
        .'"about_money":{"type":"boolean","description":"'.self::ABOUT_MONEY_DESCRIPTION.'"}'
        .'},"required":["text","about_money"]}';

    /** Instruktivní výsledek pro model (návrh §1.3): paměť zatím nevznikla, nic na ní neslibuj. */
    public const string NOTED = 'Poznámka čeká na řemeslníka. Zapamatuješ si ji, jen když ji potvrdí; '
        .'zákazníkovi neslibuj, že si ji pamatuješ.';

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
        return [AssistantMode::Customer, AssistantMode::Phone];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return $this->question->ask($call, $run, [
            'kind' => CustomerNoteContent::NAME,
            'text' => $call->input['text'] ?? null,
            // Běžná poznámka jen s výslovným `false`; cokoli jiného je o penězích.
            'about_money' => ($call->input['about_money'] ?? null) !== false,
        ], self::NOTED)->reached(self::REACHED);
    }
}

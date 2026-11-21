<?php

namespace App\Domain\Assistant\Modes\Customer;

use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\ToneBrief;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Internal\TurnAnswer;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\Customer\EnquiryCard\TurnEnquiryCards;
use App\Domain\Assistant\Modes\ModeContext;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\SkipCustomerReply\SkipCustomerReplyTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Assistant\TurnHandoff;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\InternalCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Closure;

/**
 * Režim zákazník (návrh §1.5): odpověď zákazníkovi, který napsal z výlohy, mailem, SMS nebo sdílením. Haiku-třída nastavení (`effort: low`,
 * `thinking: off`), jeden nástroj na odpověď, rada po 5 voláních ostatních nástrojů (výsledky tlačí k odpovědi) a tvrdá pojistka 20 volání
 * (#1189, rozhodnutí zakladatele), po ní záloha předání (invariant §1.3); provedená odpověď se do nich nepočítá.
 *
 * Zákazníkovi vede jen `reply_customer` po kontrole, nebo šablona z kódu (invariant §1.3); text modelu mimo nástroj ne. Odpovědí tah končí,
 * model se po ní už nevolá; odpovědí na kartě schválení taky (zákazník mezitím šablonu, #630) a samotným předáním (zákazník šablonu
 * předání, #1069). Tah, který skončí textem bez odpovědi, dostane jedno vynucené volání se schématem `reply_customer` ({@see finish()},
 * #1070). Tah bez odeslané odpovědi končí až potom zálohou invariantu: zákazník dostane šablonu předání a řemeslník návrh předání.
 */
final readonly class CustomerMode implements TurnMode
{
    private const string OPENING = 'Před tvoji odpověď se v této zprávě sama přidá věta „%s“. Pozdrav i představení tedy zákazník dostane v ní, ty se v textu nezdrav, nepředstavuj a jdi rovnou k věci.';

    public function __construct(
        private CustomerOutbox $outbox,
        private CustomerDelivery $delivery,
        private ReplyCustomerTool $reply,
        private SkipCustomerReplyTool $skip,
        private TurnJournal $journal,
    ) {}

    public function name(): string
    {
        return AssistantMode::Customer->value;
    }

    public function mode(): AssistantMode
    {
        return AssistantMode::Customer;
    }

    /** Parťák v rozhovoru se zákazníkem nejedná za uživatele: stojí na straně zákazníka. */
    public function actor(AssistantTurn $turn): Actor
    {
        return Actor::assistant($turn->companyId);
    }

    /** Rozsah dává zákazník místnosti, ne nástroj (review #348 S2). */
    public function scope(AssistantTurn $turn): TurnScope
    {
        return TurnScope::customer($this->customer($turn));
    }

    /** Mluví se zákazníkem místnosti: z paměti jen potvrzená fakta o něm a jeho zakázkách, kromě zakázek ke kontrole (#738). */
    public function memoryAudience(AssistantTurn $turn): MemoryAudience
    {
        $customer = $this->customer($turn);

        return MemoryAudience::customer($customer, CompanyContext::run($turn->companyId, fn () => app(JobsUnderReview::class)->ofPerson($customer)));
    }

    public function toolCallLimit(): int
    {
        return 20;
    }

    public function toolCallAdvice(): int
    {
        return 5;
    }

    public function atToolLimit(AssistantTurn $turn): TurnFinish
    {
        return TurnFinish::fallBack(FallbackReason::ToolLimit);
    }

    /** Místo na odpověď je vždycky (§2.2); odmítnutá volání se do pojistky počítají ({@see ReplyCustomerTool::MAX_FAILED_CALLS}), po ní jde zákazníkovi šablona ({@see atToolLimit()}). */
    public function answerTool(): string
    {
        return ReplyCustomerTool::NAME;
    }

    /**
     * Instrukce režimu (`instructions.md`, vrstva 3). Tón a oslovení zákazníka v nich nejsou: jsou
     * to dohody řemeslníka ve vrstvě 4 a 5 ({@see ToneBrief}, #408).
     */
    public function instructions(): string
    {
        return (string) file_get_contents(__DIR__.'/instructions.md');
    }

    /**
     * Za firmou scénář (návrh §1.2, §2.2); bere se z kontejneru až tady, registr režimů je singleton. Před subjektem věta o začátku
     * odpovědi, rozhodnutí zakladatele k #720: „Model ví a nezdraví“. Jen odpověď, kterou opravdu začne oznámení AI, nese větu o něm;
     * ostatní odpovědi nic takového nedostanou a pozdraví, když se to hodí. Text modelu kód nečte ani nemění (ADR 0041).
     */
    public function context(AssistantTurn $turn, TurnInputs $inputs): ModeContext
    {
        $script = app(Script::class)->for($turn->companyId, $inputs->personId, $inputs->last()->source, $turn->startedAt);
        $disclosure = $this->outbox->openingDisclosure($turn->subjectId, $inputs->last()->id);

        return new ModeContext(company: ["Scénář:\n".$script->promptText()], beforeSubject: $disclosure === null ? [] : [sprintf(self::OPENING, $disclosure)]);
    }

    /**
     * Rozhodnutí zakladatele 16. 11. 2026: „Haiku s přemýšlením, Sonnet po zítřku (Recommended)“.
     * Srovnání na šesti dřív padajících případech (#221): Haiku bez přemýšlení 8/18, s přemýšlením
     * 12/18 za stejnou cenu a dobu tahu.
     */
    public function thinking(): Thinking
    {
        return Thinking::Adaptive;
    }

    public function effort(): Effort
    {
        return Effort::Low;
    }

    public function parallelToolCalls(): bool
    {
        return false;
    }

    /** Vstupy z běhu tahu nebere (`TurnMode::takesInputsMidTurn()`). */
    public function takesInputsMidTurn(): bool
    {
        return false;
    }

    public function seesPendingQuestions(): bool
    {
        return true;
    }

    public function sources(): array
    {
        return ['storefront', 'email', 'sms', 'share'];
    }

    /** Nový tah odpoví na nezodpovězené zprávy zákazníka. */
    public function startsFrom(): string
    {
        return TurnJournal::MESSAGE;
    }

    public function queue(): string
    {
        return 'assistant';
    }

    /** Návrh z rozhovoru se zákazníkem odpovídá na jeho zprávu. */
    public function proposalOrigin(): InitiatedBy
    {
        return InitiatedBy::Reply;
    }

    /** Zákazníkova věc: Bára u ní s řemeslníkem nebyla, ale kdo kartu vyřídil, se jí na to může zeptat (#802). */
    public function cardOutcomeGoesToDecider(): bool
    {
        return true;
    }

    /** Zákazníkovi se tokeny nestreamují (návrh §1.3): dostane jen celou zprávu po kontrole. */
    public function stream(AssistantTurn $turn): ?Closure
    {
        return null;
    }

    /** Předá, co volání podává zákazníkovi ({@see CustomerDelivery}). */
    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        return $this->delivery->handOver($this->actor($turn), $turn, $callKey, $outcome);
    }

    /**
     * Tah bez odpovědi (návrh §1.3, #1070): text modelu mimo nástroj zákazník nedostane, tak jádro jednou zavolá
     * model se schématem `reply_customer` ({@see TurnFinish::answer()}) a záloha předání přijde až po něm.
     * Nevynucuje se, kde má zákazník dostat šablonu, ne další text ({@see forcesAnswer()}). Vyřízený tah dostane karty poptávek (#1198).
     */
    public function finish(TurnEnd $end): TurnFinish
    {
        if ($this->answered($end->turn)) {
            app(TurnEnquiryCards::class)->settle($end->turn);

            return TurnFinish::done();
        }

        return $this->forcesAnswer($end->turn) ? TurnFinish::answer(FallbackReason::NoCustomerReply) : TurnFinish::fallBack(FallbackReason::NoCustomerReply);
    }

    /**
     * Šablonu dostane, když tah má vstup, na který odpovídá, a zákazníkovi ještě neodešla odpověď:
     * tah předá zákazníkovi nejvýš jednu zprávu (invariant §1.3), i když skončí zálohou až po ní.
     */
    public function notifiesCustomer(AssistantTurn $turn, TurnInputs $inputs): bool
    {
        return ! $inputs->isEmpty() && ! $this->answered($turn);
    }

    /**
     * Pod klíči volání je zpráva: zákazník odpověď má, odmítnutá odpověď se nepočítá. Vyřízený je i navazující tah, ve kterém Bára podle
     * řemeslníka nic nenapíše ({@see SkipCustomerReplyTool}, #827), a tah s kartou, ke které zákazník šablonu nepotřeboval (#1182).
     */
    public function answered(AssistantTurn $turn): bool
    {
        return $this->reply->replied($turn) || $this->skip->skipped($turn) || $this->delivery->spared($turn);
    }

    /**
     * Šablona modulu důvodu (šablona předání, v úsporném režimu potvrzení příjmu) jako odpověď na poslední vstup
     * tahu ({@see CustomerDelivery::fallbackHandoff()}).
     */
    public function fallBack(AssistantTurn $turn, TurnInputs $inputs, TurnFallback $fallback): void
    {
        $this->delivery->fallbackHandoff($this->actor($turn), $turn, $inputs->last()->id, $fallback->customerTemplate());
    }

    /** Karty poptávek dostane i tah, který skončil zálohou: poptávka z něj zůstala (#1198). */
    public function afterFallback(AssistantTurn $turn): void
    {
        app(TurnEnquiryCards::class)->settle($turn);
    }

    /**
     * Smí tah bez odpovědi dostat vynucené volání? Ne po předání, i když šablonu předání odchozí zprávy odmítly (otázka předání z tahu,
     * nebo odkaz odpovědi na předání, které už čeká, review #1077), ani po kartě schválení, na kterou zákazník čeká (#630, i stažené): věc
     * je u řemeslníka a další text by šel mimo ně. Ne v navazujícím tahu: schéma odpovědi neumí `skip_customer_reply`
     * ({@see SkipCustomerReplyTool}, rozhodnutí manažera 14. 11. 2026). A ne v místnosti bez člověka, která nemá kudy odepsat: volání by
     * zaplatilo odpověď, která neodejde. Kudy odepsat má, vynucuje se: Bára se zeptá, s kým mluví (#478, zakladatel: „Zeptá se, pak
     * navrhne“; dnes takový kanál není, {@see CustomerOutbox::answersUnknown()}). V režimu „mluvím jen já“ se vynucuje: odpověď z
     * vynuceného volání jde řemeslníkovi na kartu jako každá jiná (#1071). Výjimky pro předání a odkaz `reply_customer` jsou druhá linie:
     * tah, který skončil voláním, jádro nevynucuje samo ({@see TurnAnswer::ask()}), takže rozhodují jen u textového konce (obnova po pádu,
     * karta z jiného nástroje). Zdroje a předání se berou z kontejneru až tady: přes subjekty tahu drží registr režimů.
     */
    private function forcesAnswer(AssistantTurn $turn): bool
    {
        return ! app(TurnSources::class)->of($turn)->followsUp()
            && ! app(TurnHandoff::class)->exists($turn)
            && $this->journal->steps($turn)->pendingQuestions(ReplyCustomerTool::NAME) === []
            && CompanyContext::run($turn->companyId, fn (): bool => (RoomCustomer::of($turn->subjectId) !== null || $this->outbox->answersUnknown($turn->subjectId))
                && ! $this->cardAnswers($turn));
    }

    /**
     * Je v tahu karta, na kterou zákazník čeká (#630)? Karta s příkazem, o kterém zákazník neví ({@see InternalCommand}, přiřazení
     * místnosti, #478), vynucenou odpověď nevypne: tah po návrhu i bez něj skončí stejně, takže z chování neznámý nepozná, jestli kandidát
     * byl. Nečitelný příkaz se počítá jako karta, na kterou čeká (dřívější chování). Registr příkazů z kontejneru až tady, kvůli pořadí
     * sestavení.
     */
    private function cardAnswers(AssistantTurn $turn): bool
    {
        $commands = app(DeferredCommands::class);

        return Proposal::query()->where('turn_id', $turn->id)->where('type', ApprovalType::NAME)->get(['payload'])
            ->contains(function (Proposal $card) use ($commands): bool {
                $call = $card->payload['command'] ?? null;
                $name = is_array($call) ? ($call['type'] ?? null) : null;
                $command = is_string($name) ? $commands->find($name) : null;

                return ! $command instanceof InternalCommand;
            });
    }

    /** Zákazník místnosti tahu; `null` = místnost bez člověka. */
    private function customer(AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, fn () => RoomCustomer::of($turn->subjectId));
    }
}

<?php

namespace App\Domain\Assistant\Modes\Customer;

use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\CustomerAgreements\CustomerAgreements;
use App\Domain\Assistant\Context\ToneBrief;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Fallbacks\TurnFallback;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\Customer\Channels\ChannelInstructionsRegistry;
use App\Domain\Assistant\Modes\Customer\EnquiryCard\TurnEnquiryCards;
use App\Domain\Assistant\Modes\Customer\ForcedAnswer\ForcedAnswer;
use App\Domain\Assistant\Modes\Customer\InFlight\CustomerInFlight;
use App\Domain\Assistant\Modes\Customer\ToolMemory\CustomerToolMemory;
use App\Domain\Assistant\Modes\ModeContext;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\ToolMemory\RemembersToolResults;
use App\Domain\Assistant\ToolMemory\ToolMemoryPolicy;
use App\Domain\Assistant\ToolMemory\ToolMemoryReach;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\SkipCustomerReply\SkipCustomerReplyTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Režim zákazník (návrh §1.5): odpověď zákazníkovi, který napsal z výlohy, mailem, SMS nebo
 * sdílením. Nastavení `effort: low`, `thinking: adaptive`, výchozí model v `config/ai.php` (`ai.modes`, Sonnet 5.5), jeden nástroj na odpověď,
 * rada po 5 voláních ostatních nástrojů (výsledky tlačí k odpovědi) a tvrdá pojistka 20 volání (#1189, rozhodnutí zakladatele),
 * po ní záloha předání (invariant §1.3); provedená odpověď se do nich nepočítá.
 *
 * Zákazníkovi vede jen `reply_customer` po kontrole, nebo šablona z kódu (invariant §1.3); text
 * modelu mimo nástroj ne. Odpovědí tah končí, model se po ní už nevolá; odpovědí na kartě schválení
 * taky (zákazník mezitím šablonu, #630) a samotným předáním (zákazník šablonu předání, #1069). Tah, který
 * skončí textem bez odpovědi, dostane jedno vynucené volání se schématem `reply_customer` ({@see finish()},
 * #1070). Tah bez odeslané odpovědi končí až potom zálohou invariantu: zákazník dostane šablonu předání
 * a řemeslník návrh předání.
 *
 * Výsledky nástrojů si Bára pamatuje do dalších tahů téhož rozhovoru s týmž zákazníkem ({@see CustomerToolMemory}, #1662).
 */
final readonly class CustomerMode implements RemembersToolResults
{
    private const string OPENING = 'Před tvoji odpověď se v této zprávě sama přidá věta „%s“. Pozdrav i představení tedy zákazník dostane v ní, ty se v textu nezdrav, nepředstavuj a jdi rovnou k věci.';

    public function __construct(
        private CustomerOutbox $outbox,
        private CustomerDelivery $delivery,
        private ReplyCustomerTool $reply,
        private SkipCustomerReplyTool $skip,
        private ForcedAnswer $forced,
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

    public function toolMemory(): ToolMemoryPolicy
    {
        return CustomerToolMemory::policy();
    }

    public function toolMemorySince(AssistantTurn $turn): ?CarbonImmutable
    {
        return CustomerToolMemory::since($turn);
    }

    public function toolMemoryReach(AssistantTurn $turn): ToolMemoryReach
    {
        return CustomerToolMemory::reach($turn);
    }

    public function toolCallAdvice(): int
    {
        return 5;
    }

    public function toolCallNotice(): string
    {
        return sprintf('Obvykle ti na tah stačí %d volání nástrojů. Žádná informace se nezamlčí a nic se ti nezakazuje, po nich ale výsledky nástrojů připomínají, ať konverzaci dokončíš odpovědí.', $this->toolCallAdvice());
    }

    /** TODO(#746): texty pro model se ladí s evaly. */
    public function toolCallReminder(int $calls): string
    {
        return sprintf('V tomto tahu máš za sebou %d volání nástrojů, obvyklých je %d. Dokonči konverzaci: odpověz zákazníkovi, a když něco ještě nevíš, řekni mu to. Nástroje dál fungují a vrací všechna data; zavolej další jen tehdy, když bez něj nejde odpovědět správně.', $calls, $this->toolCallAdvice());
    }

    public function atRoundGuard(AssistantTurn $turn): TurnFinish
    {
        return TurnFinish::fallBack(FallbackReason::ToolLimit);
    }

    /** Místo na odpověď je vždycky (§2.2); pokusy hlídá nástroj ({@see ReplyCustomerTool::MAX_FAILED_CALLS}), na pojistce kol jde zákazníkovi šablona ({@see atRoundGuard()}). */
    public function answerTool(): string
    {
        return ReplyCustomerTool::NAME;
    }

    /**
     * Instrukce režimu (`instructions.md`, vrstva 3). Tón a oslovení zákazníka v nich nejsou: jsou
     * to dohody řemeslníka ve vrstvě 4 a 5 ({@see ToneBrief}, #408).
     *
     * TODO(#746): věta o dohodách s řemeslníkem a tvrzení agreement (#1220) bez evalu.
     */
    public function instructions(): string
    {
        return (string) file_get_contents(__DIR__.'/instructions.md');
    }

    /**
     * Za firmou scénář (návrh §1.2, §2.2); bere se z kontejneru až tady, registr režimů je singleton.
     * Před subjektem věta o začátku odpovědi, rozhodnutí zakladatele k #720: „Model ví a nezdraví“.
     * Jen odpověď, kterou opravdu začne oznámení AI, nese větu o něm; ostatní odpovědi nic takového
     * nedostanou a pozdraví, když se to hodí. Text modelu kód nečte ani nemění (ADR 0041). Za ní pokyny kanálu odpovědi
     * ({@see ChannelInstructionsRegistry}, #1036), mimo cachovaný prefix sdílený všemi kanály.
     *
     * Před scénářem dohody pro všechny zákazníky, před subjektem jen pro tohoto ({@see CustomerAgreements}, #1220), za ním co mu právě odchází ({@see CustomerInFlight}, #1993).
     */
    public function context(AssistantTurn $turn, TurnInputs $inputs): ModeContext
    {
        $script = app(Script::class)->for($turn->companyId, $inputs->personId, $inputs->last()->source, $turn->startedAt);
        $disclosure = $this->outbox->openingDisclosure($turn->subjectId, $inputs->last()->id);
        $channel = app(ChannelInstructionsRegistry::class)->for($this->outbox->writtenReplyChannel($turn->subjectId, $inputs->last()->id));
        [$everyone, $customer] = app(CustomerAgreements::class)->briefs($inputs->personId, $turn->startedAt, TurnClock::timezone());

        return new ModeContext(
            // Dohody pro všechny jsou stálé, scénář se mění s časem a zákazníkem: dohody stojí před ním kvůli prefixu cache.
            company: array_values(array_filter([$everyone, "Scénář:\n".$script->promptText()], 'is_string')),
            beforeSubject: array_values(array_filter([$disclosure === null ? null : sprintf(self::OPENING, $disclosure), $channel, $customer], 'is_string')),
            afterSubject: array_filter([app(CustomerInFlight::class)->of($turn, $inputs)], 'is_string'),
        );
    }

    /**
     * Rozhodnutí zakladatele 16. 11. 2026: „Haiku s přemýšlením, Sonnet po zítřku (Recommended)“. Srovnání na šesti
     * dřív padajících případech (#221): Haiku bez přemýšlení 8/18, s přemýšlením 12/18 za stejnou cenu a dobu tahu.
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
        return ['storefront', 'email', 'sms', 'share', 'portal'];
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
     * Tah bez odpovědi (návrh §1.3, #1070): text modelu mimo nástroj zákazník nedostane, tak jádro jednou zavolá model se schématem `reply_customer` ({@see TurnFinish::answer()}) a záloha předání přijde až po něm.
     * Nevynucuje se, kde má zákazník dostat šablonu, ne další text ({@see ForcedAnswer::forcesAnswer()}).
     */
    public function finish(TurnEnd $end): TurnFinish
    {
        app(TurnEnquiryCards::class)->settle($end->turn);
        if ($this->answered($end->turn)) {
            return TurnFinish::done();
        }

        return $this->forced->forcesAnswer($end->turn) ? TurnFinish::answer(FallbackReason::NoCustomerReply) : TurnFinish::fallBack(FallbackReason::NoCustomerReply);
    }

    /**
     * Šablonu dostane, když tah má vstup, na který odpovídá, a zákazníkovi ještě neodešla odpověď:
     * tah předá zákazníkovi nejvýš jednu zprávu (invariant §1.3), i když skončí zálohou až po ní. Ne se zákazem kontaktu (#1038): stačí šablona předání, všechny šablony zálohy mají její původ (test).
     */
    public function notifiesCustomer(AssistantTurn $turn, TurnInputs $inputs): bool
    {
        return ! $inputs->isEmpty() && ! $this->answered($turn) && ! $this->delivery->refusedTemplate($turn, HandoffTemplate::NAME);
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

    /** Kartu poptávky dostane i tah, který skončil zálohou mimo {@see finish()} (pojistka kol, opakovaný pád, zmizelé vstupy). */
    public function afterFallback(AssistantTurn $turn): void
    {
        app(TurnEnquiryCards::class)->settle($turn);
    }

    /** Zákazník místnosti tahu; `null` = místnost bez člověka. */
    private function customer(AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, fn () => RoomCustomer::of($turn->subjectId));
    }
}

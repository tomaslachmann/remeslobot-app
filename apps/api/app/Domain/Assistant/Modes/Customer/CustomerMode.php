<?php

namespace App\Domain\Assistant\Modes\Customer;

use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\ToneBrief;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Modes\ScriptedMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Subjects\TurnInputs;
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
use Closure;

/**
 * Režim zákazník (návrh §1.5): odpověď zákazníkovi, který napsal z výlohy, mailem, SMS nebo
 * sdílením. Haiku-třída nastavení (`effort: low`, `thinking: off`), jeden nástroj na odpověď,
 * strop 5 volání ostatních nástrojů, provedená odpověď se do něj nepočítá.
 *
 * Zákazníkovi vede jen `reply_customer` po kontrole, nebo šablona z kódu (invariant §1.3); text
 * modelu mimo nástroj ne. Odpovědí tah končí, model se po ní už nevolá; odpovědí na kartě schválení
 * taky (zákazník mezitím šablonu, #630) a samotným předáním (zákazník šablonu předání, #1069). Tah bez
 * odeslané odpovědi končí zálohou invariantu: zákazník dostane šablonu předání a řemeslník návrh předání.
 *
 * TODO(#216): model, který skončí textem bez nástroje, zatím dostane zálohu místo vynuceného volání.
 */
final readonly class CustomerMode implements ScriptedMode
{
    private const string OPENING = 'Před tvoji odpověď se v této zprávě sama přidá věta „%s“. Pozdrav i představení tedy zákazník dostane v ní, ty se v textu nezdrav, nepředstavuj a jdi rovnou k věci.';

    public function __construct(private CustomerOutbox $outbox, private CustomerDelivery $delivery, private ReplyCustomerTool $reply, private SkipCustomerReplyTool $skip) {}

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
        return 5;
    }

    /**
     * Odpověď má místo vždycky, i s dalším pokusem z návrhu §2.2. Provedená volání hlídá nástroj
     * ({@see ReplyCustomerTool::MAX_FAILED_CALLS}), volání, která brána odmítla, se do stropu počítají,
     * takže tah nemůže běžet donekonečna.
     */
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
     * Rozhodnutí zakladatele k #720: „Model ví a nezdraví“. Jen odpověď, kterou opravdu začne oznámení
     * AI, nese větu o něm; ostatní odpovědi nic takového nedostanou a pozdraví, když se to hodí.
     * Text modelu kód nečte ani nemění (ADR 0041).
     */
    public function openingBrief(AssistantTurn $turn, TurnInputs $inputs): ?string
    {
        $disclosure = $this->outbox->openingDisclosure($turn->subjectId, $inputs->last()->id);

        return $disclosure === null ? null : sprintf(self::OPENING, $disclosure);
    }

    public function thinking(): Thinking
    {
        return Thinking::Off;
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

    public function finish(TurnEnd $end): TurnFinish
    {
        return $this->answered($end->turn) ? TurnFinish::done() : TurnFinish::fallBack(FallbackReason::NoCustomerReply);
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
     * Pod klíči volání je zpráva: zákazník odpověď má, odmítnutá odpověď se nepočítá. Vyřízený je i navazující
     * tah, ve kterém Bára podle řemeslníka zákazníkovi nic nenapíše ({@see SkipCustomerReplyTool}, #827).
     */
    public function answered(AssistantTurn $turn): bool
    {
        return $this->reply->replied($turn) || $this->skip->skipped($turn);
    }

    /** Šablona předání jako odpověď na poslední vstup tahu ({@see CustomerDelivery::fallbackHandoff()}). */
    public function fallBack(AssistantTurn $turn, TurnInputs $inputs): void
    {
        $this->delivery->fallbackHandoff($this->actor($turn), $turn, $inputs->last()->id);
    }

    public function afterFallback(AssistantTurn $turn): void {}

    /** Zákazník místnosti tahu; `null` = místnost bez člověka. */
    private function customer(AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, fn () => RoomCustomer::of($turn->subjectId));
    }
}

<?php

namespace App\Domain\Assistant\Modes\Customer;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Result;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\ToneBrief;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnStop;
use App\Domain\Assistant\Modes\ScriptedMode;
use App\Domain\Assistant\Modes\TurnScope;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\SkipCustomerReply\SkipCustomerReplyTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Režim zákazník (návrh §1.5): odpověď zákazníkovi, který napsal z výlohy, mailem, SMS nebo
 * sdílením. Haiku-třída nastavení (`effort: low`, `thinking: off`), jeden nástroj na odpověď,
 * strop 5 volání ostatních nástrojů, provedená odpověď se do něj nepočítá.
 *
 * Zákazníkovi vede jen `reply_customer` po kontrole, nebo šablona z kódu (invariant §1.3); text
 * modelu mimo nástroj ne. Odpovědí tah končí, model se po ní už nevolá; odpovědí na kartě schválení
 * taky (zákazník mezitím šablonu, #630). Tah bez odeslané odpovědi končí zálohou invariantu: zákazník
 * dostane šablonu předání a řemeslník návrh předání.
 *
 * TODO(#216): model, který skončí textem bez nástroje, zatím dostane zálohu místo vynuceného volání.
 */
final readonly class CustomerMode implements ScriptedMode
{
    private const string OPENING = 'Před tvoji odpověď se v této zprávě sama přidá věta „%s“. Pozdrav i představení tedy zákazník dostane v ní, ty se v textu nezdrav, nepředstavuj a jdi rovnou k věci.';

    public function __construct(private CustomerOutbox $outbox, private MessageTemplates $templates, private ReplyCustomerTool $reply, private SkipCustomerReplyTool $skip) {}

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

    /**
     * Odpověď po kontrole pošle zákazníkovi s klíčem volání; po pádu ji volání vrátí bez odpovědi,
     * takže se neposílá znovu. Text prošel tvrzeními a kontrolou v nástroji a jde mimo bránu:
     * strop verdiktu nastaví výslovně ({@see VerdictCeiling::explicit()}). Odmítnutí je chyba volání:
     * zpráva pod klíčem nevznikne, model se znovu nevolá a tah skončí zálohou, protože {@see finish()}
     * zprávu nenajde. Bloky zákazník nedostává, nástroje, které je podávají, režim nemá.
     */
    public function handOver(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        $card = $this->reply->awaitsApproval($turn, $callKey, $outcome) ? $outcome->proposalId : null;

        if ($card === null && $outcome->reply === null) {
            return $outcome;
        }
        // Těsně před odesláním: tah, který psal nad cizími zprávami, nic nepředá (#692).
        if ($this->stopped($turn, $callKey, $outcome)) {
            return ToolOutcome::endingError(ReplyCustomerTool::CANNOT_REPLY);
        }
        if ($card !== null) {
            return $this->meanwhile($turn, $callKey, $outcome);
        }
        // Odpověď a nabídnuté časy v ní (#714) v jedné transakci: odešla zpráva, nabídka je zapsaná, obnovený
        // tah už ani jedno nepředává. Tvrzení se berou z kontejneru až tady (scoped služby).
        $reply = $outcome->reply;
        $actor = $this->actor($turn)->under(VerdictCeiling::explicit());
        $result = CompanyContext::run($turn->companyId, function () use ($turn, $callKey, $reply, $actor): Result {
            $sent = $this->outbox->send($actor, $turn->subjectId, $reply, InitiatedBy::Reply, $callKey, $turn->lastInputId);
            app(ReplyClaims::class)->recordOffers($turn, $reply->claims, $sent, "{$callKey}:offers");

            return $sent;
        });

        if ($result->ok()) {
            return $outcome;
        }
        Log::warning('Odchozí zprávy odmítly odpověď po kontrole, zákazník dostane šablonu předání.', ['turn_id' => $turn->id, 'code' => $result->data['code'] ?? null, 'reason' => $result->reason]);

        // Vrácení přiřazení mohlo přijít až během zařazení; slib „rovnou odpověděla“ pak neplatí.
        $this->stopped($turn, $callKey, $outcome);

        return ToolOutcome::endingError(ReplyCustomerTool::CANNOT_REPLY);
    }

    /** Přestal tah platit? Pak se stáhne i karta nebo zpráva „rovnou odpověděla“, kterou volání založilo. */
    private function stopped(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): bool
    {
        if (! app(TurnStop::class)->applies($turn)) {
            return false;
        }
        if ($outcome->proposalId !== null) {
            app(Proposals::class)->withdraw($this->actor($turn), $outcome->proposalId, "{$callKey}:stopped");
        }

        return true;
    }

    /**
     * Odpověď čeká na kartě schválení (#630): zákazník hned dostane šablonu bez ceny pod klíčem
     * odvozeným z klíče volání, takže je to jediná zpráva tahu a záloha předání po ní nevznikne
     * ({@see answered()}); řemeslník má jen kartu. Tah končí (rozhodnutí manažera 7. 11. 2026:
     * zákazník v tahu nejvýš jednu odpověď), i když odchozí zprávy šablonu odmítnou: druhá odpověď by
     * šla mimo kartu. Pak tah skončí zálohou a karta se stáhne (rozhodnutí zakladatele 9. 11. 2026
     * k #796: „Kartu stáhnout, jen předání (Recommended)“): zákazníkovi zůstane „řekne vám to
     * řemeslník“ a řemeslník má jednu věc k vyřízení, předání.
     *
     * TODO(#216): po zamítnutí, stažení nebo „neprovedeno“ Bára zákazníkovi nic nenapíše, přestože slíbila „ozvu se“.
     */
    private function meanwhile(AssistantTurn $turn, string $callKey, ToolOutcome $outcome): ToolOutcome
    {
        $result = $this->outbox->send($this->actor($turn)->under(VerdictCeiling::explicit()), $turn->subjectId, $this->templates->render(ReplyPendingTemplate::NAME), InitiatedBy::Reply, TurnKey::pending($callKey), $turn->lastInputId);

        if (! $result->ok()) {
            Log::warning('Odchozí zprávy odmítly šablonu k odpovědi na kartě, karta se stáhne a zákazník dostane šablonu předání.', ['turn_id' => $turn->id, 'code' => $result->data['code'] ?? null, 'reason' => $result->reason]);
            if ($outcome->proposalId !== null) {
                app(Proposals::class)->withdraw($this->actor($turn), $outcome->proposalId, "{$callKey}:refused");
            }
        }

        return new ToolOutcome($outcome->text, false, $outcome->actionInvocationId, $outcome->proposalId, endsTurn: true);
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

    /**
     * Šablona předání jako odpověď na poslední vstup tahu. Text je z kódu, ne z modelu, a jde mimo
     * bránu: strop verdiktu nastaví výslovně ({@see VerdictCeiling::explicit()}, #344).
     */
    public function fallBack(AssistantTurn $turn, TurnInputs $inputs): void
    {
        $result = $this->outbox->send($this->actor($turn)->under(VerdictCeiling::explicit()), $turn->subjectId, $this->templates->render(HandoffTemplate::NAME), InitiatedBy::Reply, TurnKey::final($turn->id), $inputs->last()->id);

        if ($result->ok()) {
            Log::info('Zákazník dostal šablonu předání.', ['turn_id' => $turn->id]);
        } else {
            Log::warning('Odchozí zprávy šablonu předání odmítly, předání řemeslníkovi slibuje víc.', ['turn_id' => $turn->id, 'code' => $result->data['code'] ?? null, 'reason' => $result->reason]);
        }
    }

    public function afterFallback(AssistantTurn $turn): void {}

    /** Zákazník místnosti tahu; `null` = místnost bez člověka. */
    private function customer(AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, fn () => RoomCustomer::of($turn->subjectId));
    }
}

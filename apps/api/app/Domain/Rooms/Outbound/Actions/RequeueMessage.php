<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rooms\Outbound\Acts\MessageActs;
use App\Domain\Rooms\Outbound\Dispatch\DispatchMessage;
use App\Domain\Rooms\Outbound\MessageApproval;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\Outbound\Resend\ResendJudgments;
use App\Domain\Rooms\Outbound\SendTime;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\Outbound\UndoWindow;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;
use App\Domain\Rooms\Outbound\Windows\WindowQuestion;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Zprávu znovu zařadí jako nový pokus jen po souhlasu řemeslníka (odložený příkaz
 * `resend_message`), nikdy sama:
 * - `unknown` (rozhodnutí zakladatele 3. 11. 2026, bod 5): neví se, jestli došla;
 * - `withdrawn`, kterou dispečer stáhl a rozhodnutí nechal řemeslníkovi ({@see ClaimMessage},
 *   `ask = resend`): e-mail starší 24 h (rozhodnutí zakladatele 3. 11. 2026: „24 hodin, pak
 *   otázka“), nebo opakované odeslání, když přeověření neprošlo (zákazník mezitím napsal).
 *   Důvod v návrhu musí sedět na důvod stažení. Řemeslník řekl „pošli i tak“, proto se
 *   pokus označí `confirmed_at` (okamžik odpovědi, {@see self::confirmedSince()}): stáří ho znovu
 *   nezastaví a přeověření počítá jen to, co přišlo po souhlasu (#685).
 * - `withdrawn`, kterou stáhlo přeověření obsahu bez otázky a po vrácené změně zase platí (ADR 0050): otázku založilo
 *   pravidlo vrácené změny. Když mezitím platit přestala, nový pokus nevznikne a karta řekne proč
 *   ({@see Rechecks::whyStale()}).
 *
 * Nový pokus má vlastní referenci u poskytovatele a okno na vrácení jako první zařazení
 * ({@see UndoWindow}, #752); tiché hodiny a strop platí dál. Akci smí provést jen odložený příkaz
 * schváleného návrhu „Poslat znovu?“ k této zprávě (ověří ho sama, `not_approved`).
 *
 * S volbou „Ráno v …“ (`waitsForWindow`, #465) nový pokus počká na okno zpráv firmy stejně jako zařazení
 * ({@see QueueMessage}) a do té doby jde vrátit; firma s vypnutým oknem ho odmítne `initiation_closed`.
 *
 * Zákazník mezitím napsal (#199, zakladatel 3. 11. 2026: „zalezi co napsal“): u zprávy `unknown` nový pokus
 * nevznikne a zpráva se nezmění. Akce zapíše, že čeká úsudek ({@see ResendJudgments}), a vrátí
 * `outcome` {@see self::NEEDS_JUDGMENT}; poslat, stáhnout, nebo stáhnout a říct řemeslníkovi rozhodne myslící
 * tah ({@see RequeueJudgedMessage}, {@see WithdrawJudgedMessage}).
 */
final readonly class RequeueMessage implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    /** Výsledek bez nového pokusu: zákazník mezitím napsal a o zprávě rozhodne úsudek (#199). */
    public const string NEEDS_JUDGMENT = 'needs_judgment';

    /**
     * @param  string  $proposalId  schválený návrh „Poslat znovu?“ právě k této zprávě
     * @param  bool  $waitsForWindow  nový pokus počká na okno zpráv firmy („Ráno v …“)
     */
    public function __construct(public string $messageId, public string $proposalId, public bool $waitsForWindow = false) {}

    /** Zákazník místnosti zprávy: pod stropem neprojde krok nad zprávou jiného zákazníka. */
    public function customerId(): ?string
    {
        return RoomCustomer::ofMessage($this->messageId);
    }

    /**
     * Jde zprávu po souhlasu poslat znovu? `$reason` musí sedět na důvod stažení. Zpráva, jejíž vstup se
     * vrácením přiřazení odstěhoval do jiné místnosti, znovu nejde (rozhodnutí zakladatele 8. 11. 2026, #692),
     * stejně jako odpověď člověku, jehož údaje se mezitím vymazaly (#1569).
     */
    public static function resendable(RoomMessage $message, ?string $reason): bool
    {
        if ($message->reply_to_id !== null) {
            $input = RoomMessage::query()->whereKey($message->reply_to_id)->where('room_id', $message->room_id)->first();
            if ($input === null || $input->author?->erased_at !== null) {
                return false;
            }
        }

        return match ($message->status) {
            OutboundStatus::Unknown => $reason === null,
            OutboundStatus::Withdrawn => $reason !== null && $reason === $message->status_reason,
            default => false,
        };
    }

    public function handle(ActionContext $context): array
    {
        // Okno zpráv se čte pod sdíleným zámkem nastavení jako u zařazení a převzetí ({@see QueueMessage},
        // {@see ClaimMessage}); pořadí zámků je stejné: nejdřív nastavení, pak zpráva (review #1865 kolo 2, L1).
        OutboundSettingsLock::shared($context);
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);

        if (! $this->approved($message)) {
            throw new Rejection('not_approved', 'Znovu jde poslat jen zprávu, kterou řemeslník schválil návrhem „Poslat znovu?“.');
        }

        $reason = $message->status === OutboundStatus::Withdrawn ? $message->status_reason : null;

        if (! self::resendable($message, $reason)) {
            // Čte ho model a Bára ho řemeslníkovi převypráví. TODO(#746): text pro model bez evalu.
            throw new Rejection('not_resendable', 'Znovu jde poslat jen zprávu, o které nevím, jestli došla, nebo kterou jsem stáhla s otázkou na tebe.', ['status' => $message->status?->value]);
        }
        // Otázka po vrácené změně mohla čekat, než se věc změnila znovu (odešla nová verze, zákazník nabídku přijal):
        // nový pokus by přeověření stáhlo tiše a karta by řekla „hotovo“ (review #2447 S1).
        $stale = app(Rechecks::class)->whyStale($message);
        if ($stale !== null) {
            throw new Rejection('not_resendable', $stale, ['status' => $message->status?->value]);
        }
        $judgments = app(ResendJudgments::class);
        $blocking = $judgments->blocking($message);
        if ($blocking !== null) {
            $judgments->block($context, $message, $this->proposalId, $blocking);

            return ['outcome' => self::NEEDS_JUDGMENT, 'message_id' => $message->id, 'reason' => $blocking];
        }
        // Jedno čtení hodin databáze (#756 A5): okno nového pokusu i hranice souhlasu z téhož okamžiku.
        $now = app(RoomTimeline::class)->clock();

        $said = self::confirmedSince($this->proposalId, $now);

        return self::confirmedAttempt($context, $message, $now, $said, $reason === null ? $message->confirmed_at : $said, $this->waitsForWindow);
    }

    /**
     * Nový pokus zprávy zamčené volajícím po souhlasu řemeslníka: okno na vrácení jako první zařazení ({@see UndoWindow},
     * #752), tiché hodiny a otázka na širší okno jako zařazení ({@see QueueMessage}). Sdílí ho „Poslat znovu?“ a puštění
     * připomínky platby po odpovědi řemeslníka (#1522). Volající drží sdílený zámek nastavení ({@see OutboundSettingsLock}).
     *
     * @param  CarbonImmutable  $saidAt  kdy řemeslník řekl „ano“: od té chvíle platí jeho souhlas proti dohodám ({@see MessageActs::releasedByMember()})
     * @param  CarbonImmutable|null  $confirmedAt  od kdy souhlas platí: přeověření počítá jen to, co přišlo potom (#685)
     * @param  bool  $waitsForWindow  nový pokus počká na okno zpráv firmy („Ráno v …“)
     * @return array<string, mixed>
     *
     * @throws Rejection
     */
    public static function confirmedAttempt(ActionContext $context, RoomMessage $message, CarbonImmutable $now, CarbonImmutable $saidAt, ?CarbonImmutable $confirmedAt, bool $waitsForWindow = false): array
    {
        $company = Company::current();
        $window = app(MessageWindows::class)->get((string) $message->send_window);
        // Od téhle chvíle zprávu pouští člen, ne dohoda, takže bez odkladu už na dobu zpráv nečeká.
        $message->act = MessageActs::releasedByMember($message->act, $saidAt);
        // Zprávu, která čeká, podrží už nový pokus stejně jako zařazení, ne až převzetí po okně na vrácení: věta
        // souhlasu („čeká a odejde …“) pak platí hned (review #1865 L4).
        $heldUntil = self::heldUntil($message, $waitsForWindow, $now);
        $queued = self::newAttempt($context, $message, app(UndoWindow::class)->endsAt($message->channel, $now), $heldUntil, $confirmedAt);
        if ($heldUntil !== null) {
            app(WindowQuestion::class)->askIfHeld($context, $company, $window, $message, $now);
        }

        return $queued;
    }

    /**
     * Do kdy nový pokus zprávy počká na dobu zpráv ({@see SendTime::heldUntil()}); `null` = odejde hned.
     *
     * @throws Rejection `initiation_closed`, když má čekat a řemeslník zahajování vypnul
     */
    public static function heldUntil(RoomMessage $message, bool $deferred, CarbonImmutable $now): ?CarbonImmutable
    {
        return app(SendTime::class)->heldUntil($message->initiated_by ?? throw new LogicException("Zpráva {$message->id} nemá původ."), $message->act, $deferred, (string) $message->send_window, $now, $message->valid_until);
    }

    /** Dopadl nový pokus jako „čeká na úsudek“ (#199)? */
    public static function needsJudgment(Result $result): bool
    {
        return $result->ok() && ($result->data['outcome'] ?? null) === self::NEEDS_JUDGMENT;
    }

    /**
     * Zařadí zprávu zamčenou volajícím jako nový pokus; společné pro souhlas řemeslníka a úsudek ({@see RequeueJudgedMessage}).
     * Vrátí výsledek zařazení pro {@see DispatchMessage::afterQueued()}.
     *
     * @return array<string, mixed>
     */
    public static function newAttempt(ActionContext $context, RoomMessage $message, CarbonImmutable $dispatchAfter, ?CarbonImmutable $heldUntil, ?CarbonImmutable $confirmedAt): array
    {
        StatusChange::apply($context, $message, OutboundStatus::Queued, [
            'attempt' => $message->attempt + 1,
            'lookups' => 0,
            'dispatch_after' => $dispatchAfter,
            'held_until' => $heldUntil,
            // Stáří nového pokusu se počítá od jeho okna, ne od dřívějšího „Poslat i tak“ u stropu.
            'age_since' => null,
            // Dřívější pokus mohl dojít: „Vrátit“ v okně zruší jen tento pokus ({@see UndoMessage}). Příznak patří
            // zprávě, ne pokusu: drží i přes stažení a další „Poslat znovu“ či „Poslat i tak“.
            'retries_unknown' => $message->retries_unknown || $message->status === OutboundStatus::Unknown,
            'status_reason' => null,
            'confirmed_at' => $confirmedAt,
        ]);

        return ['message_id' => $message->id, 'attempt' => $message->attempt, ...DispatchMessage::times($message)];
    }

    /**
     * Okamžik souhlasu kartou `$proposalId`: dřívější z odpovědi řemeslníka a teď (`$now`). Obojí je na hodinách databáze
     * jako `created_at` zpráv (#756 A5). Provedení může přijít o minuty později (worker stojí) a co
     * zákazník mezitím napsal, musí zprávu zastavit; dřívější hranice nejvýš přidá otázku, nikdy
     * nepustí zprávu bez kontroly. Jedna definice pro „Poslat znovu?“ i puštění připomínky platby (#1522).
     */
    public static function confirmedSince(string $proposalId, CarbonImmutable $now): CarbonImmutable
    {
        $answeredAt = app(Proposals::class)->answeredAt($proposalId);

        return $answeredAt !== null && $answeredAt->lt($now) ? $answeredAt : $now;
    }

    /**
     * Obrana do hloubky: schválený návrh místnosti zprávy, který žádá právě tuto zprávu.
     *
     * @throws Rejection
     */
    private function approved(RoomMessage $message): bool
    {
        $input = MessageApproval::input($message, $this->proposalId, ResendMessageCommand::NAME, ApprovalType::NAME);

        return ($input['message_id'] ?? null) === $message->id;
    }
}

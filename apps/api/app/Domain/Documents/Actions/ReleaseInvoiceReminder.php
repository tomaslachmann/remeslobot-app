<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Rechecks\PaymentQuestion\PaymentQuestionRecheck;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use Illuminate\Database\Eloquent\Builder;

/**
 * Řemeslník řekl „Nezaplatil, připomeň“ (#1522; zakladatel 22. 12. 2026: „Odejde schválená“): připomínka platby,
 * kterou už dřív schválil a která zákazníkovi neodešla, odejde bez nové karty. Je to poslední připomínka zákazníka
 * z místnosti (s `$documentId` jen k té faktuře):
 * - čeká ve frontě: dostane souhlas k teď (`confirmed_at`), takže ji před odesláním nezastaví to, co zákazník
 *   napsal a na co řemeslník právě odpověděl;
 * - stáhlo ji před odesláním přeověření, protože otázka na platbu čekala ({@see PaymentQuestionRecheck}): zařadí se jako nový pokus se souhlasem k teď, s oknem na
 *   vrácení a tichými hodinami jako každé zařazení ({@see RequeueMessage::confirmedAttempt()}).
 * Před odesláním se přeověří znovu jako každá zpráva: zaplacená faktura ani zákaz kontaktu ji nepustí a co zákazník
 * napíše potom, ji zastaví. Připomínku, která odešla, vrátil ji řemeslník nebo ji zastavilo něco jiného než otázka na
 * platbu, akce nechá být a odmítne ({@see self::NOTHING}): karta skončí neprovedená, výsledek jde řemeslníkovi do rozhovoru a
 * novou připraví Bára tam, podle dohody. Text zprávy se nemění.
 *
 * Třída rizika „na potvrzení“: odpověď řemeslníka na kartě je souhlas a akce běží za něj.
 */
final readonly class ReleaseInvoiceReminder implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    /** Co se s připomínkou stalo (`outcome`). */
    public const string CONFIRMED = 'confirmed';

    public const string REQUEUED = 'requeued';

    /** Kód důvodu, když není co pustit; karta pak skončí neprovedená a Bára to řemeslníkovi řekne v rozhovoru. */
    public const string NOTHING = 'no_reminder_waiting';

    public const string NOTHING_WAITS = 'U zákazníka nečeká žádná schválená připomínka platby, takže nic neodešlo. Připomínku je potřeba připravit znovu.';

    /** @param  string|null  $documentId  faktura z karty; `null` = poslední připomínka zákazníka, ať je ke kterékoli */
    public function __construct(public string $roomId, public ?string $documentId = null) {}

    public function customerId(): ?string
    {
        return RoomCustomer::of($this->roomId);
    }

    public function handle(ActionContext $context): array
    {
        // Pořadí zámků jako u zařazení a nového pokusu: nejdřív nastavení, pak zpráva ({@see RequeueMessage}).
        OutboundSettingsLock::shared($context);
        $latest = RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($this->roomId))
            ->where('direction', MessageDirection::Outbound)->where('template', InvoiceReminderTemplate::NAME)
            ->when($this->documentId !== null, fn (Builder $reminders) => $reminders->whereRaw(ReminderMessageKey::DOCUMENT_SQL.' = ?', [ReminderMessageKey::keyed((string) $this->documentId)]))
            ->orderByDesc('created_at')->orderByDesc('id')->value('id');
        if (! is_string($latest)) {
            throw new Rejection(self::NOTHING, self::NOTHING_WAITS);
        }
        $message = LockedAggregate::find(RoomMessage::class, $latest);
        $now = app(RoomTimeline::class)->clock();
        if ($message->status === OutboundStatus::Queued) {
            AggregateVersion::advance($message, $message->version);
            $message->fill(['confirmed_at' => $now])->save();

            return ['outcome' => self::CONFIRMED, 'message_id' => $message->id];
        }
        if ($message->status !== OutboundStatus::Withdrawn || $message->status_reason !== PaymentQuestionRecheck::NAME) {
            throw new Rejection(self::NOTHING, self::NOTHING_WAITS);
        }

        return ['outcome' => self::REQUEUED, ...RequeueMessage::confirmedAttempt($context, $message, $now, $now)];
    }
}

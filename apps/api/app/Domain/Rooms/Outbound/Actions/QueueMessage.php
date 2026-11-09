<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Company\Company;
use App\Domain\People\Person;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Events\MessageQueued;
use App\Domain\Rooms\Outbound\Limits\InitiatedLimit;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\RefuseOutbound;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;
use App\Domain\Rooms\Outbound\Windows\WindowQuestion;
use App\Domain\Rooms\ReturnedAssignment;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use Carbon\CarbonImmutable;

/**
 * Zařadí odchozí zprávu parťáka, nebo řemeslníka, který píše sám (#180), do místnosti ve stavu
 * `queued` (agregát zpráva, §9.4).
 * Odešle ji až dispečer po commitu: po konci okna na vrácení (mail a SMS 1 minuta, rozhodnutí
 * zakladatele 3. 11. 2026, bod 1; jinak hned) a u zahajované zprávy po konci tichých hodin.
 * Strop zahajovaných zpráv počítá odeslané zprávy, hlídá ho až převzetí ({@see InitiatedLimit}).
 *
 * Režim „mluvím jen já“ pustí jen obsah, který smí ven bez řemeslníka (šablona předání,
 * schválená odpověď); jiný odmítne `silent_mode`.
 */
final readonly class QueueMessage implements Action, ConcernsCustomer, ConfirmUntilGranted
{
    /** Okno na vrácení zprávy mailem a SMS. */
    public const int UNDO_SECONDS = 60;

    public function __construct(
        public string $roomId,
        public string $channel,
        public string $replyToId,
        public string $body,
        public InitiatedBy $initiatedBy,
        public bool $allowedWhenSilent,
        public string $idempotencyKey,
        public string $sendWindow,
        public ?CarbonImmutable $validUntil = null,
        public ?string $template = null,
        public ?string $proposalId = null,
        public ?string $approvedBy = null,
        /** Za koho zpráva mluví: parťák, nebo řemeslník, který píše sám (#180). */
        public AuthorKind $author = AuthorKind::Assistant,
    ) {}

    public function customerId(): ?string
    {
        return RoomCustomer::of($this->roomId);
    }

    public function handle(ActionContext $context): array
    {
        $room = AggregateLookup::find(Room::class, $this->roomId);
        // Nastavení před místností: okno se čte pod sdíleným zámkem, změna nastavení počká (L-2).
        OutboundSettingsLock::shared($context);
        RoomRecords::lock($context, $room);
        $room->refresh();
        if ($room->assigned_room_id !== null) {
            $room = RoomRedirect::resolve($room->assigned_room_id);
            RoomRecords::lock($context, $room);
        }

        // Pod zámkem místnosti: vrácení je buď hotové a odpověď tahu, který předběhlo, neodejde, nebo počká na ni (#692).
        $turnId = TurnKey::turnId($this->idempotencyKey);
        if ($turnId !== null && ReturnedAssignment::overtook($room->id, $turnId)) {
            throw new Rejection(RefuseOutbound::ASSIGNMENT_RETURNED, 'Přiřazení se mezitím vrátilo, odpověď už neplatí.');
        }

        // Po vrácení přiřazení už vstup nemusí patřit místnosti, kterou před zámkem vybral outbox.
        if (app(RoomTimeline::class)->replyInput($room->id, $this->replyToId) === null) {
            throw new Rejection(RefuseOutbound::INPUT_GONE, 'Zpráva od zákazníka, na kterou to navazovalo, už tu není.');
        }

        if (! $this->allowedWhenSilent && $room->person_id !== null
            && Person::query()->findOrFail($room->person_id)->reply_mode === ReplyMode::Silent) {
            throw new Rejection('silent_mode', 'Zákazník je v režimu „mluvím jen já“: dostane jen šablonu předání.');
        }

        $company = Company::current();
        $now = now()->toImmutable();
        $window = app(MessageWindows::class)->get($this->sendWindow);
        $opensAt = app(MessageOrigins::class)->of($this->initiatedBy)->heldByQuietHours()
            ? app(QuietHours::class)->opensAt($company, $now, $window->of($company)) ?? throw new Rejection(ClaimMessage::INITIATION_CLOSED, 'Řemeslník parťákovi zahajování zpráv vypnul.')
            : $now;

        $message = RoomMessage::query()->create([
            'room_id' => $room->id,
            'direction' => MessageDirection::Outbound,
            'author_kind' => $this->author,
            'channel' => app(Channels::class)->get($this->channel)->name(),
            'body' => $this->body,
            'reply_to_id' => $this->replyToId,
            'status' => OutboundStatus::Queued,
            'initiated_by' => $this->initiatedBy,
            'dispatch_after' => app(Channels::class)->get($this->channel)->undoable() ? $now->addSeconds(self::UNDO_SECONDS) : $now,
            'held_until' => $opensAt > $now ? QuietHours::holdUntil($opensAt, $this->validUntil) : null,
            'send_window' => $this->sendWindow,
            'attempt' => 1,
            'valid_until' => $this->validUntil,
            'local_date' => (string) $company->timezone->localDate($now),
            'idempotency_key' => $this->idempotencyKey,
            'template' => $this->template,
            'proposal_id' => $this->proposalId,
            'approved_by' => $this->approvedBy,
        ]);
        $context->record(MessageQueued::class, $message->id, ['room_id' => $room->id, 'channel' => $message->channel, 'initiated_by' => $this->initiatedBy->value]);

        if ($message->held_until !== null) {
            app(WindowQuestion::class)->askIfHeld($context, $company, $window, $message, $now);
        }

        return [
            'message_id' => $message->id,
            'room_id' => $room->id,
            'status' => OutboundStatus::Queued->value,
            'dispatch_after' => $message->dispatch_after?->toIso8601ZuluString('microsecond'),
            'held_until' => $message->held_until?->toIso8601ZuluString('microsecond'),
        ];
    }
}

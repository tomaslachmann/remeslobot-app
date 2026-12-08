<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;

/**
 * Zapíše, jak dopadlo odeslání nebo dohledání pokusu `$attempt` u poskytovatele: odesláno
 * (s ID u poskytovatele), neodešlo (s kódem důvodu od transportu ve `status_reason`, ať ho nese
 * i událost změny stavu), nebo se neví. Výsledek starého pokusu, zprávy, kterou dispečer ještě
 * nepřevzal (`queued`), ani přechod, který §9.4 nedovolí (zpráva už je dál), nic nezmění:
 * `applied = false`.
 */
final readonly class RecordDispatch implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(
        public string $messageId,
        public int $attempt,
        public OutboundStatus $status,
        public ?string $provider = null,
        public ?string $providerMessageId = null,
        public ?string $reason = null,
    ) {}

    /** Zákazník místnosti zprávy: pod stropem neprojde krok nad zprávou jiného zákazníka. */
    public function customerId(): ?string
    {
        return RoomCustomer::ofMessage($this->messageId);
    }

    public function handle(ActionContext $context): array
    {
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);

        // Výsledek patří jen převzatému pokusu: zprávu ve frontě nemění; `queued → unknown` smí jen „Vrátit“ (#752, #756 P2).
        if ($message->attempt !== $this->attempt || in_array($message->status, [null, OutboundStatus::Queued], true) || ! $message->status->canMoveTo($this->status)) {
            return ['applied' => false, 'status' => $message->status?->value];
        }
        StatusChange::apply($context, $message, $this->status, [
            'status_reason' => $this->reason,
            ...array_filter([
                'provider' => $this->provider,
                'provider_message_id' => $this->providerMessageId,
            ], fn (?string $value) => $value !== null),
        ]);

        return ['applied' => true, 'status' => $this->status->value, 'reason' => $this->reason];
    }
}

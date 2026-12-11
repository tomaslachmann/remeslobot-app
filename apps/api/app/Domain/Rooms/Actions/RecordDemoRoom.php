<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Internal\InboundChecks;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\MessageDirection;

/**
 * Ukázková místnost ukázkového zákazníka pro `demo:seed` (#1187): jedna příchozí SMS, na kterou jde
 * řemeslníkovi psát. Zapisuje jen systém a záměrně bez události `room.message_received`: ta by
 * spustila tah zákazníka na modelu a podnět Hlídače. Skutečné zprávy chodí přes `Inbox`.
 */
final readonly class RecordDemoRoom implements Action, ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, WithoutArea
{
    public function __construct(
        public string $personId,
        public string $providerMessageId,
        public string $body,
        public string $channel,
    ) {}

    /** @throws Rejection `demo_only`, `person_merged` */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('demo_only', 'Ukázkovou místnost zakládá jen demo:seed.');
        }
        // Člověk před místností jako u sloučení lidí; sloučený místnost nedostane (`person_merged`, #1113).
        $person = UnmergedPerson::share($this->personId);
        $room = RoomRecords::forPerson($context, $person->id);
        $message = $room->messages()->firstOrCreate(
            ['provider' => 'demo', 'provider_message_id' => $this->providerMessageId],
            ['direction' => MessageDirection::Inbound, 'author_kind' => AuthorKind::Customer, 'author_person_id' => $person->id, 'channel' => InboundChecks::channel($this->channel)->name(), 'body' => $this->body],
        );

        return ['room_id' => $room->id, 'message_id' => $message->id];
    }
}

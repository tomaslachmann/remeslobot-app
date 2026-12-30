<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\JobChoice\JobChoice;
use App\Domain\Rooms\MoveMessages;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Room;

/**
 * Řemeslník řekl, že se zprávy kontaktní osoby čekající v místnosti `$roomId` ({@see JobChoice}, #137) týkají zakázky
 * `$jobId`: přejdou do místnosti jejího současného zákazníka a Bára je tam vyřídí jako každou jinou zprávu. Místnost osoby
 * zůstane jí, přesouvají se jen čekající zprávy. K vymazanému zákazníkovi nic nejde (`person_erased`).
 */
final readonly class MoveAwaitingMessages implements Action, AlwaysConfirm, ConcernsCustomer, CustomerNever
{
    public function __construct(public string $roomId, public string $jobId) {}

    public function customerId(): string
    {
        return JobCustomer::of($this->jobId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $source = AggregateLookup::find(Room::class, $this->roomId);
        // Pořadí zámků jako u přiřazení místnosti ({@see AssignRoom}): nastavení, člověk, místnosti.
        OutboundSettingsLock::shared($context);
        $customerId = JobCustomer::shareForText($this->jobId)->customer_person_id;
        $source = RoomRecords::lockPath($context, $source);
        $target = RoomRecords::forPerson($context, $customerId);

        return ['room_id' => $target->id, 'message_ids' => MoveMessages::awaiting($context, $source, $target)];
    }
}

<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;

/**
 * Obsah zprávy platí déle (řemeslník u termínu zvolil „ještě počkat“ a lhůta na potvrzení se
 * posunula): zprávám ve frontě, jejichž klíč začíná `$keyPrefix`, posune `valid_until`. Zadržení
 * zruší, ať převzetí okno a platnost spočítá znovu ({@see ClaimMessage}). Odeslané ani stažené
 * zprávy nemění. Zámek místnosti před zámkem zprávy, jako zařazení a převzetí.
 */
final readonly class ExtendMessageValidity implements Action
{
    public function __construct(
        public string $keyPrefix,
        public CarbonImmutable $validUntil,
    ) {}

    public function handle(ActionContext $context): array
    {
        $queued = RoomMessage::query()->where('status', OutboundStatus::Queued)
            ->where('idempotency_key', 'like', addcslashes($this->keyPrefix, '\\%_').'%')->get(['id'])->map(fn (RoomMessage $message) => $message->id)->all();
        $extended = [];

        foreach ($queued as $id) {
            RoomRecords::lock($context, AggregateLookup::find(Room::class, AggregateLookup::find(RoomMessage::class, $id)->room_id));
            $message = LockedAggregate::find(RoomMessage::class, $id);

            if ($message->status === OutboundStatus::Queued) {
                AggregateVersion::advance($message, $message->version);
                $message->fill(['valid_until' => $this->validUntil, 'held_until' => null])->save();
                $extended[] = $message->id;
            }
        }

        return ['message_ids' => $extended];
    }
}

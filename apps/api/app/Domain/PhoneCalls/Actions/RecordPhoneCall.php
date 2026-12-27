<?php

namespace App\Domain\PhoneCalls\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\PhoneCalls\PhoneCall;
use App\Domain\Rooms\Room;
use Carbon\CarbonImmutable;

/**
 * Založí hovor s odpovědí na jeho začátek. Hovor se stejným `callId` ve firmě už nezakládá ani nemění, i při souběhu
 * (unikát). Místnost volajícího už založil dřívější příkaz (agregát = jedna transakce, ADR 0038); zprávu do ní nepíše.
 */
final readonly class RecordPhoneCall implements Action, CustomerNever, Free
{
    /**
     * Bez vět a konfigurace relace nemá Bára co říct, proto hovor nepřebírá a volajícímu dál zvoní.
     *
     * TODO(#256): věty. TODO(#1019): konfigurace relace; nese údaje volajícího, takže s ní musí odpověď zmizet při výmazu
     * člověka. TODO(#1047): varianta a tah hovoru. TODO(#1024): soukromé číslo zůstane odmítnuté, skryté dostane místnost.
     */
    private const array ANSWER = ['answer' => false];

    public function __construct(
        public string $callId,
        public ?string $roomId,
        public CarbonImmutable $startedAt,
    ) {}

    public function handle(ActionContext $context): array
    {
        $room = $this->roomId === null ? null : AggregateLookup::find(Room::class, $this->roomId);
        $call = PhoneCall::query()->firstOrCreate(
            ['call_id' => $this->callId],
            ['room_id' => $room?->id, 'started_at' => $this->startedAt, 'answer' => self::ANSWER],
        );

        return ['phone_call_id' => $call->id];
    }
}

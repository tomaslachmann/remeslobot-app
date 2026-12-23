<?php

namespace App\Domain\Appointments\Rechecks\SlotsStillFree;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Templates\AlternativeTimes;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Appointments\Templates\SlotsMember;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;
use App\Support\Json\JsonObjects;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Zpráva s nabídkou dvou jiných časů (`apology_two_slots`, `unconfirmed_two_slots`, #231) čeká na odeslání (tiché hodiny, okno firmy)
 * a některý z nabízených časů mezitím obsadili: zákazník by si vybral čas, který už není, a podruhé slyšel, že nevyjde
 * (review #1349 S2). Zpráva neodejde. Časy i člena, v jehož kalendáři jsou, čte z řádku zprávy, z týchž tvrzení jako
 * text ({@see AlternativeTimes::recorded()}, {@see SlotsMember::recorded()}, review #1349 L2 a kolo 3 L1), a ptá se na
 * ně stejně jako u času, který Bára už nabídla ({@see AlternativeSlots::stillFree()}). Na tom, kdo
 * ji poslal, nezáleží. Neodejde ani zpráva k uvolněnému termínu (podle klíče), místo kterého si zákazník mezitím vybral
 * jiný čas ({@see Appointment::hasNewerTime()}, review #2276 L4). Zprávu, která časy nabízí, ale člena nenese nebo nese cizího či neaktivního, ověřit nejde,
 * a proto neodejde (při pochybnosti se zpráva zastaví). Stažená zpráva je podnět myšlení, které může poslat omluvu
 * s jinými časy. Zpráv bez nabízených časů se to netýká.
 *
 * Kalendář dostává v konstruktoru (review #1349 L3): registr přeověření se skládá z kontejneru při každém volání
 * (`RoomsServiceProvider`), takže scoped svátky kalendáře nedrží nic, co žije celý běh workeru.
 */
final readonly class SlotsStillFreeRecheck implements Recheck
{
    public function __construct(private AlternativeSlots $slots) {}

    public function name(): string
    {
        return 'offered_slots_taken';
    }

    /** Obsazený čas nejde nabídnout ani se souhlasem řemeslníka. */
    public function askOnRetry(): bool
    {
        return false;
    }

    public function stillValid(RoomMessage $message): bool
    {
        $claims = JsonObjects::listed($message->claims);
        $offered = $this->offered($claims);
        if ($offered === []) {
            return true;
        }
        $released = AppointmentMessageKey::releasedOf((string) $message->idempotency_key);
        if ($released !== null && Appointment::query()->find($released)?->hasNewerTime() === true) {
            return false;
        }
        $member = array_find($claims, fn (array $claim): bool => ($claim['kind'] ?? null) === SlotsMember::KIND)['user_id'] ?? null;
        $now = CarbonImmutable::now();

        return is_string($member) && array_all($offered, fn (TimeRange $slot): bool => $this->slots->stillFree($member, $slot, $now));
    }

    /**
     * Časy, které zpráva nabízí podle svého řádku; prázdné, když je nenese.
     *
     * @param  list<array<string, mixed>>  $claims
     * @return list<TimeRange>
     */
    private function offered(array $claims): array
    {
        $claim = array_find($claims, fn (array $claim): bool => ($claim['kind'] ?? null) === AlternativeTimes::KIND) ?? [];
        /** @var list<array{start: string, end: string}> $slots */
        $slots = array_values(array_filter(JsonObjects::listed($claim['slots'] ?? null), fn (array $slot): bool => is_string($slot['start'] ?? null) && is_string($slot['end'] ?? null)));

        return array_map(fn (array $slot): TimeRange => new TimeRange(CarbonImmutable::parse($slot['start']), CarbonImmutable::parse($slot['end'])), $slots);
    }
}

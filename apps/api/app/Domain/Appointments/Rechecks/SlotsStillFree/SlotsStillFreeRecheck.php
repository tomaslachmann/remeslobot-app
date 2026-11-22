<?php

namespace App\Domain\Appointments\Rechecks\SlotsStillFree;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Templates\AlternativeTimes;
use App\Domain\Appointments\Templates\AppointmentMessageKey;
use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;
use App\Support\Json\JsonObjects;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Omluva s nabídkou dvou jiných časů (`apology_two_slots`, #231 část 4) čeká na odeslání (tiché hodiny, okno firmy)
 * a některý z nabízených časů mezitím obsadili: zákazník by si vybral čas, který už není, a podruhé slyšel, že nevyjde
 * (review #1349 S2). Zpráva neodejde. Časy čte z řádku zprávy, z týchž tvrzení jako text ({@see AlternativeTimes::recorded()},
 * review #1349 L2), a ptá se na ně stejně jako u času, který Bára už nabídla ({@see AlternativeSlots::stillFree()}).
 * Kalendář je člena uvolněného termínu z klíče ({@see AppointmentMessageKey::released()}); šablonu bez něj (poslanou
 * jinudy než nabídkou z myšlení) přeověření nechá být. Stažená zpráva je podnět myšlení, které může poslat omluvu
 * s jinými časy. Ostatních zpráv se to netýká.
 *
 * TODO(#231): člena brát z řádku zprávy, ne z tvaru klíče, ať se přeověří každá `apology_two_slots` bez ohledu na
 * odesílatele (review #1349 kolo 3 L1). Tvrzení šablony ID nenese (bílá listina hodnot v `OutboundBoundaryTest`),
 * takže to chce nový druh tvrzení pro člena; dnes omluvu posílá jen nabídka z myšlení s klíčem `released()`.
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
        $offered = $this->offered($message);
        $released = AppointmentMessageKey::releasedOf((string) $message->idempotency_key);
        if ($offered === [] || $released === null) {
            return true;
        }
        $worker = Appointment::query()->whereKey($released)->value('worker_user_id');
        $now = CarbonImmutable::now();

        return is_string($worker) && array_all($offered, fn (TimeRange $slot): bool => $this->slots->stillFree($worker, $slot, $now));
    }

    /**
     * Časy, které zpráva nabízí podle svého řádku; prázdné, když je nenese.
     *
     * @return list<TimeRange>
     */
    private function offered(RoomMessage $message): array
    {
        $claim = array_find(JsonObjects::listed($message->claims), fn (array $claim): bool => ($claim['kind'] ?? null) === AlternativeTimes::KIND) ?? [];
        /** @var list<array{start: string, end: string}> $slots */
        $slots = array_values(array_filter(JsonObjects::listed($claim['slots'] ?? null), fn (array $slot): bool => is_string($slot['start'] ?? null) && is_string($slot['end'] ?? null)));

        return array_map(fn (array $slot): TimeRange => new TimeRange(CarbonImmutable::parse($slot['start']), CarbonImmutable::parse($slot['end'])), $slots);
    }
}

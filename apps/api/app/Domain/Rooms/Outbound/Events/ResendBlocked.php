<?php

namespace App\Domain\Rooms\Outbound\Events;

use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Outbound\Resend\ResendJudgments;
use App\Domain\Rooms\RoomRedirect;

/**
 * „Poslat znovu?“ řemeslník schválil, ale zákazník mezitím napsal (#199, zakladatel 3. 11. 2026: „zalezi co napsal“):
 * zpráva zůstala, jak byla, a o tom, jestli ji poslat, stáhnout, nebo stáhnout a říct řemeslníkovi, rozhodne úsudek
 * modelu v myslícím tahu nad místností. Proto je to podnět k místnosti ({@see Cueing}, #191).
 *
 * V logu jsou jen odkazy a kódy, žádný text (ADR 0040): místnost, schválená karta, kód přeověření, které zprávu
 * zastavilo, a verze zprávy v okamžiku zastavení. Podle verze se pozná, že úsudek ještě čeká
 * ({@see ResendJudgments}): cokoli, co zprávu potom změní, ho uzavře.
 */
final class ResendBlocked implements Cueing
{
    public function name(): string
    {
        return 'room.resend_blocked';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'room_message';
    }

    public function payload(): array
    {
        return [
            'room_id' => Field::id(),
            'proposal_id' => Field::id(),
            'reason' => Field::code(),
            'message_version' => Field::integer(),
        ];
    }

    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        /** @var array{room_id: string} $payload schéma typu události */
        $payload = $event->payload;
        $room = RoomRedirect::find($payload['room_id']);

        return $room === null ? null : CueSubject::room($room->id);
    }
}

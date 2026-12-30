<?php

namespace App\Domain\Assistant\ClaimChecks;

use App\Domain\Rooms\RoomMessage;

/** Kterých záznamů se týkaly dřívější zprávy Báry, pro podklad `assistant_said` ({@see CheckFacts}, #137). */
interface MessageRecords
{
    /**
     * Klíč `claims` obalu podle id zprávy; zpráva, u které o žádném záznamu neví, chybí. Bere celou historii naráz, ať
     * počet dotazů neroste s její délkou. Zakázku jmenuje, jen když patří zákazníkovi místnosti `$roomId`. Čte ve firmě volajícího.
     *
     * @param  list<RoomMessage>  $messages
     * @return array<string, array{claims: list<array{kind: string, id: string, job?: string}>}>
     */
    public function of(array $messages, string $roomId): array;
}

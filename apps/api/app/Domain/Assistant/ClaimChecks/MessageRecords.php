<?php

namespace App\Domain\Assistant\ClaimChecks;

use App\Domain\Rooms\RoomMessage;

/** Kterých záznamů se týkala dřívější zpráva Báry, pro podklad `assistant_said` ({@see CheckFacts}, #137). */
interface MessageRecords
{
    /**
     * Klíč `claims` obalu zprávy, prázdné pole, když o žádném záznamu neví. Čte ve firmě volajícího.
     *
     * @return array{claims?: list<array{kind: string, id: string, job?: string}>}
     */
    public function of(RoomMessage $message): array;
}

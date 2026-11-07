<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use LogicException;

/**
 * Zákazník tahu v rozhovoru se zákazníkem a kanál zprávy, na kterou tah odpovídá. Zákazník je
 * vždy zákazník místnosti tahu, nikdy argument modelu (#345 G5); kanál je zdroj nové poptávky.
 * Sdílí ji podržení termínu ({@see HoldAppointment\HoldScene}) i založení poptávky (#445).
 */
final readonly class TurnCustomer
{
    private function __construct(
        public string $customerId,
        public string $sourceChannel,
    ) {}

    /** Zákazník a kanál vstupu tahu; `null` v místnosti bez člověka. Čte ve firmě z `CompanyContext::run()` volajícího. */
    public static function of(AssistantTurn $turn): ?self
    {
        $customerId = RoomCustomer::of($turn->subjectId);
        if ($customerId === null) {
            return null;
        }
        $source = RoomMessage::query()->whereKey($turn->lastInputId)->value('channel');

        return new self($customerId, is_string($source) ? $source : throw new LogicException('Vstup tahu nemá kanál.'));
    }
}

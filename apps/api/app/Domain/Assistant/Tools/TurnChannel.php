<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Rooms\RoomMessage;
use LogicException;

/**
 * Kanál zprávy, na kterou tah odpovídá: zdroj nové poptávky (podržení termínu i nová poptávka,
 * #345 G5, #445). Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final class TurnChannel
{
    public static function of(AssistantTurn $turn): string
    {
        $channel = RoomMessage::query()->whereKey($turn->lastInputId)->value('channel');

        return is_string($channel) ? $channel : throw new LogicException('Vstup tahu nemá kanál.');
    }
}

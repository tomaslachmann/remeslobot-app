<?php

namespace Tests\Support\Outbound;

use App\Domain\Rooms\Outbound\Rechecks\Recheck;
use App\Domain\Rooms\RoomMessage;

/**
 * Přeověření registrované jen v testu: „zákazník mezitím zaplatil“ (s doklady ho přinese
 * modul plateb). Dispečer ho obslouží bez jediné změny.
 */
final class PaidRecheck implements Recheck
{
    /** @var list<string> zprávy, u kterých už zákazník zaplatil */
    public static array $paid = [];

    public function name(): string
    {
        return 'test_paid';
    }

    public function askOnRetry(): bool
    {
        return true;
    }

    public function stillValid(RoomMessage $message): bool
    {
        // Platba v testu nemá čas: bere se jako starší než souhlas řemeslníka, který ji tedy překoná (#685).
        return $message->confirmed_at !== null || ! in_array($message->id, self::$paid, true);
    }
}

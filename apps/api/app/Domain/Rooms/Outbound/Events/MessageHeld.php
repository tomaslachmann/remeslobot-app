<?php

namespace App\Domain\Rooms\Outbound\Events;

use App\Domain\Events\EventType;
use App\Domain\Events\Schema\Field;
use App\Domain\Rooms\Outbound\Windows\MessageWindow;

/**
 * Okno zprávy ji zdrželo tak, že by do své platnosti neodešla, a širší okno, na které se jde
 * řemeslníka zeptat ({@see MessageWindow::wider()}), by ji pustilo. Otázku zakládá konzument
 * hned při zdržení (rozhodnutí zakladatele 3. 11. 2026 k review #186: „Hned při zdržení
 * (Doporučeno)“), ve stejném logu jako zdržení. Zdržení bez otázky událost nemá.
 */
final class MessageHeld implements AsksTradesman, EventType
{
    public function name(): string
    {
        return 'room.message_held';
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
            'attempt' => Field::integer(),
            'ask' => Field::code(),
        ];
    }
}

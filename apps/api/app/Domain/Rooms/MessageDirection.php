<?php

namespace App\Domain\Rooms;

/**
 * Zpráva do místnosti přišla, nebo z ní odchází. Stejné hodnoty hlídá CHECK
 * `room_messages_direction_check`.
 */
enum MessageDirection: string
{
    case Inbound = 'inbound';
    case Outbound = 'outbound';
}

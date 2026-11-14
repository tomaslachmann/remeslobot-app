<?php

namespace Tests\Support\Outbound;

use App\Domain\Rooms\RoomMessage;

/**
 * Jen pro `OutboundBoundaryTest` (#215): takhle modul šablony vypadat nesmí. Text bere z kontejneru
 * a ze záznamu, ne z tvrzení. Šablonou není, aby ji pravidlo nad šablonami nenašlo; test na ní
 * ověřuje, že pravidlo takové použití pozná.
 */
final class ContainerReader
{
    public function text(string $messageId): string
    {
        return (string) app(RoomMessage::class)->newQuery()->whereKey($messageId)->value('body');
    }
}

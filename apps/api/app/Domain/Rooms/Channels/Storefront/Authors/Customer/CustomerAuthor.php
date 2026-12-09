<?php

namespace App\Domain\Rooms\Channels\Storefront\Authors\Customer;

use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Channels\Storefront\Authors\StorefrontAuthor;
use App\Domain\Rooms\RoomMessage;

/**
 * Zprávu napsal zákazník výlohy sám, psanou i ťuknutím (#1815): vidí ji ve svém rozhovoru. Jméno nenese, popisek
 * „Vy“ ukazuje klient na jednom místě; zákazník výlohy nemá jméno, které by mu server mohl podepsat.
 */
final readonly class CustomerAuthor implements StorefrontAuthor
{
    public function name(): string
    {
        return AuthorKind::Customer->value;
    }

    public function displayName(RoomMessage $message): string
    {
        return '';
    }
}

<?php

namespace App\Domain\Rooms\Channels\Storefront\Authors\Tradesman;

use App\Domain\Company\Principal\Principal;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Channels\Storefront\Authors\StorefrontAuthor;
use App\Domain\Rooms\Outbound\Tradesman\AuthorName;
use App\Domain\Rooms\RoomMessage;

/**
 * Zprávu napsal člen firmy sám („Píšu sám“, diktát pod jeho jménem): podepíše ji jeho jménem ({@see AuthorName}),
 * bez jména zástupným slovem {@see Principal::placeholder()}.
 */
final readonly class TradesmanAuthor implements StorefrontAuthor
{
    public function name(): string
    {
        return AuthorKind::Tradesman->value;
    }

    public function displayName(RoomMessage $message): string
    {
        return AuthorName::of($message);
    }
}

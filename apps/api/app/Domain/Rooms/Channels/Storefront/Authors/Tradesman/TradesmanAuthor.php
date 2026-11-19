<?php

namespace App\Domain\Rooms\Channels\Storefront\Authors\Tradesman;

use App\Domain\Company\Principal\Principal;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Channels\Storefront\Authors\StorefrontAuthor;
use App\Domain\Rooms\RoomMessage;
use App\Models\User;

/**
 * Zprávu napsal člen firmy sám („Píšu sám“, diktát pod jeho jménem): podepíše ji jeho jménem. Bez
 * jména (účet ho nemá, zpráva z doby před #1211) zůstane zástupné slovo {@see Principal::placeholder()}.
 */
final readonly class TradesmanAuthor implements StorefrontAuthor
{
    public function name(): string
    {
        return AuthorKind::Tradesman->value;
    }

    public function displayName(RoomMessage $message): string
    {
        $name = $message->author_user_id === null ? null : User::query()->whereKey($message->author_user_id)->value('name');

        return is_string($name) && trim($name) !== '' ? $name : Principal::placeholder()->nominative;
    }
}

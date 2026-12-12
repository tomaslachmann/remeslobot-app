<?php

namespace App\Domain\Rooms\Outbound\Tradesman;

use App\Domain\Company\Principal\Principal;
use App\Domain\Rooms\RoomMessage;
use App\Models\User;

/**
 * Jméno člena firmy, který zprávu napsal sám nebo jehož jménem odešla (`author_user_id`, #1211): jediné místo pro podpis
 * ve výloze i v představení člověku, který ještě nenapsal (#1591). Bez jména (účet ho nemá, zpráva z doby před #1211)
 * zástupné slovo {@see Principal::placeholder()}.
 */
final class AuthorName
{
    public static function of(RoomMessage $message): string
    {
        $name = $message->author_user_id === null ? null : User::query()->whereKey($message->author_user_id)->value('name');

        return is_string($name) && trim($name) !== '' ? $name : Principal::placeholder()->nominative;
    }
}

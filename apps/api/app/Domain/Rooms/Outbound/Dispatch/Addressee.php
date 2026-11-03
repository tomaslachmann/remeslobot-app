<?php

namespace App\Domain\Rooms\Outbound\Dispatch;

use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * Komu odchozí zpráva patří: autor příchozí zprávy, na kterou odpovídá (i kontaktní osoba
 * místo zákazníka), bez něj člověk místnosti. Kontakt (číslo, e-mail) si podle něj dohledá
 * modul kanálu. Skryté číslo autora nemá, taková zpráva nemá kam odejít.
 */
final class Addressee
{
    public static function of(RoomMessage $message): OutgoingMessage
    {
        $personId = CompanyContext::run($message->company_id, fn () => ($message->reply_to_id === null ? null
            : RoomMessage::query()->whereKey($message->reply_to_id)->value('author_person_id'))
            ?? Room::query()->whereKey($message->room_id)->value('person_id'));

        return new OutgoingMessage(
            $message->company_id,
            $message->id,
            $message->room_id,
            is_string($personId) ? $personId : null,
            $message->body,
            "{$message->id}:{$message->attempt}",
        );
    }
}

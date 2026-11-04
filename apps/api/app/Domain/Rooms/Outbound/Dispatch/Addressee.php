<?php

namespace App\Domain\Rooms\Outbound\Dispatch;

use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Recipient;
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
        return new OutgoingMessage(
            $message->company_id,
            $message->id,
            $message->room_id,
            self::person($message->company_id, $message->room_id, $message->reply_to_id),
            $message->body,
            "{$message->id}:{$message->attempt}",
        );
    }

    /**
     * Komu by zpráva místnosti `$roomId` odpovídající na vstup `$replyToId` patřila, ještě než
     * vznikne: jediné pravidlo pro odeslání i nabídku kanálů ({@see Recipient}).
     */
    public static function recipient(string $companyId, string $roomId, ?string $replyToId): Recipient
    {
        return new Recipient($companyId, $roomId, self::person($companyId, $roomId, $replyToId));
    }

    /** Autor vstupu `$replyToId`, bez něj člověk místnosti. */
    private static function person(string $companyId, string $roomId, ?string $replyToId): ?string
    {
        $personId = CompanyContext::run($companyId, fn () => ($replyToId === null ? null
            : RoomMessage::query()->whereKey($replyToId)->value('author_person_id'))
            ?? Room::query()->whereKey($roomId)->value('person_id'));

        return is_string($personId) ? $personId : null;
    }
}

<?php

namespace App\Domain\Rooms\Outbound\Dispatch;

use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Komu odchozí zpráva patří: autor příchozí zprávy, na kterou odpovídá (i kontaktní osoba
 * místo zákazníka), bez něj člověk místnosti. Kontakt (číslo, e-mail) si podle něj dohledá
 * modul kanálu; k tomu dostane identifikátor, ze kterého ta příchozí zpráva přišla (#1037).
 * Skryté číslo autora nemá, taková zpráva nemá kam odejít.
 */
final class Addressee
{
    public static function of(RoomMessage $message): OutgoingMessage
    {
        $recipient = self::recipient($message->company_id, $message->room_id, $message->reply_to_id);

        return new OutgoingMessage(
            $message->company_id,
            $message->id,
            $message->room_id,
            $recipient->personId,
            // Adresu odkazu dostane jen kanál; uložený text nese zástupné místo (#277).
            CompanyContext::run($message->company_id, fn (): string => app(MessageLinks::class)->expand($message)),
            self::reference($message->id, $message->attempt),
            $recipient->senderIdentifierId,
        );
    }

    /** Reference pokusu `$attempt` zprávy u poskytovatele (`{message_id}:{attempt}`); podle ní se páruje doručenka. */
    public static function reference(string $messageId, int $attempt): string
    {
        return "{$messageId}:{$attempt}";
    }

    /**
     * Zpráva a pokus z reference pokusu ({@see self::reference()}); `null`, když reference tento tvar nemá
     * (cizí nebo poškozená reference v doručence).
     *
     * @return array{string, int}|null
     */
    public static function attemptOf(string $reference): ?array
    {
        $parts = explode(':', $reference);
        if (count($parts) !== 2 || ! Str::isUuid($parts[0]) || ! ctype_digit($parts[1]) || strlen($parts[1]) > 9 || (int) $parts[1] < 1) {
            return null;
        }

        return [strtolower($parts[0]), (int) $parts[1]];
    }

    /**
     * Komu by zpráva místnosti `$roomId` odpovídající na vstup `$replyToId` patřila, ještě než
     * vznikne: jediné pravidlo pro odeslání i nabídku kanálů ({@see Recipient}).
     */
    public static function recipient(string $companyId, string $roomId, ?string $replyToId): Recipient
    {
        return CompanyContext::run($companyId, function () use ($companyId, $roomId, $replyToId): Recipient {
            $input = $replyToId === null ? null : RoomMessage::query()->whereKey($replyToId)->first(['author_person_id', 'sender_identifier_id']);
            $personId = $input->author_person_id ?? Room::query()->whereKey($roomId)->value('person_id');

            return new Recipient($companyId, $roomId, is_string($personId) ? $personId : null, $input?->sender_identifier_id);
        });
    }
}

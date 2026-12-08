<?php

namespace App\Domain\Rooms\Outbound\Dispatch;

use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder;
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
        return self::recipients($companyId, [[$roomId, $replyToId]])[0];
    }

    /**
     * Zúží zprávy místností na ty, jejichž příjemce ({@see self::recipient()}) je `$personId`: odpovídají na vstup jeho
     * autora, a bez autora vstupu (nebo bez vstupu) je to zpráva do jeho místnosti. SQL dvojče pravidla výše, mění se spolu.
     *
     * @param  Builder<RoomMessage>  $messages
     * @return Builder<RoomMessage>
     */
    public static function addressedTo(Builder $messages, string $personId): Builder
    {
        return $messages->where(fn (Builder $by) => $by
            ->whereIn('reply_to_id', RoomMessage::query()->where('author_person_id', $personId)->select('id'))
            ->orWhere(fn (Builder $room) => $room
                ->whereIn('room_id', Room::query()->where('person_id', $personId)->select('id'))
                ->where(fn (Builder $noAuthor) => $noAuthor
                    ->whereNull('reply_to_id')
                    ->orWhereNotIn('reply_to_id', RoomMessage::query()->whereNotNull('author_person_id')->select('id')))));
    }

    /**
     * {@see self::recipient()} pro víc zpráv naráz (dva dotazy, ne dva na zprávu): výpis zpráv zákazníkům
     * (druh záznamu šuplíku) ukazuje příjemce u celé stránky. Pravidlo je pořád jedno, tady.
     *
     * @param  list<array{string, string|null}>  $pairs  dvojice (místnost, vstup, na který zpráva odpovídá)
     * @return list<Recipient> ve stejném pořadí jako `$pairs`
     */
    public static function recipients(string $companyId, array $pairs): array
    {
        return CompanyContext::run($companyId, function () use ($companyId, $pairs): array {
            $inputs = RoomMessage::query()->whereIn('id', array_values(array_unique(array_filter(array_column($pairs, 1)))))->get(['id', 'author_person_id', 'sender_identifier_id'])->keyBy('id');
            $rooms = Room::query()->whereIn('id', array_values(array_unique(array_column($pairs, 0))))->pluck('person_id', 'id');

            return array_map(function (array $pair) use ($companyId, $inputs, $rooms): Recipient {
                [$roomId, $replyToId] = $pair;
                $input = $replyToId === null ? null : $inputs->get($replyToId);
                $personId = $input->author_person_id ?? $rooms->get($roomId);

                return new Recipient($companyId, $roomId, is_string($personId) ? $personId : null, $input?->sender_identifier_id);
            }, $pairs);
        });
    }
}

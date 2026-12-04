<?php

namespace Tests\Support;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\ReceivedMessage;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;

/**
 * Harness pro testy místností: příjem přes `Inbox` za firmu a čtení v jejím kontextu.
 */
final class Rooms
{
    /**
     * SMS od poskytovatele; bez `$id` dostane každá zpráva nové ID poskytovatele.
     */
    public static function sms(Company $company, ?string $from, string $body = 'Dobrý den, kape mi baterie.', ?string $id = null, ?string $roomPersonId = null): ReceivedMessage
    {
        return self::receive($company, new IncomingMessage(
            channel: 'sms',
            provider: 'telnyx',
            providerMessageId: $id ?? (string) Str::uuid7(),
            body: $body,
            senderAddress: $from,
            roomPersonId: $roomPersonId,
        ));
    }

    /**
     * Příjem jako od poskytovatele a hned karanténa zprávy, kterou v aplikaci přečte až job (#1758,
     * `ScreenInboundMessage`): testy pouštějí tah rovnou, bez logu událostí a fronty.
     */
    public static function receive(Company $company, IncomingMessage $message, ?Actor $actor = null): ReceivedMessage
    {
        $inbox = app(Inbox::class);
        $received = $inbox->receive($company->id, $message, $actor);
        if ($received->messageId !== null) {
            $inbox->screen($company->id, $received->messageId);
        }

        return $received;
    }

    /**
     * Skrytý volající v rozhovoru (hovor #45): bez čísla, s klíčem rozhovoru.
     */
    public static function hiddenCall(Company $company, ?string $callId, string $body = 'Vzkaz: ozvěte se.'): ReceivedMessage
    {
        return self::receive($company, new IncomingMessage('phone', 'telnyx', (string) Str::uuid7(), $body, conversationKey: $callId));
    }

    /** Počet zapsaných příkazů firmy (osobní údaje ve vstupu se nesmí množit). */
    public static function invocations(Company $company): int
    {
        return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->count());
    }

    public static function room(Company $company, string $roomId): Room
    {
        return CompanyContext::run($company->id, fn () => Room::query()->findOrFail($roomId));
    }

    public static function message(Company $company, string $messageId): RoomMessage
    {
        return CompanyContext::run($company->id, fn () => RoomMessage::query()->findOrFail($messageId));
    }

    /**
     * Všechny místnosti firmy podle člověka (`null` = bez člověka).
     *
     * @return list<string|null>
     */
    public static function owners(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => Room::query()->orderBy('created_at')->orderBy('id')->pluck('person_id')->all());
    }

    /**
     * Zpráva zákazníka `$message` dostane čas `$at` místo času zápisu. Hodiny databáze hlídají jen
     * zápis nové zprávy; test běží v transakci, proto v akci téže firmy, ne pod vlastníkem.
     */
    public static function writtenAt(Company $company, ReceivedMessage $message, string $at): void
    {
        CompanyActions::run($company, new RunStatement('update room_messages set created_at = ? where id = ?', [$at, $message->messageId]));
    }
}

<?php

namespace App\Domain\Rooms\PersonErasure;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Events\EventLog;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\Events\MessageReceived;
use App\Domain\Rooms\Outbound\Events\MessageQueued;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Stráž pozdního zápisu ke zprávě (#1569, #242), dvojče {@see UnmergedPerson} pro zápis, který nese jen ID zprávy (vlákno
 * e-mailu, soubor, příloha). Zpráva, které výmaz člověka vzal obsah, zápis odmítne kódem `person_erased`, ať ji výmaz
 * nechal bez obsahu (místnost jiného zákazníka), nebo smazal (jeho místnost). Koho se zpráva týká, určuje stejně jako
 * {@see RoomsErasureStep}: autor, u odpovědi autor zprávy, na kterou odpovídá, a zákazník místnosti.
 *
 * Lidé se zamknou `FOR SHARE` před zprávou, ve stejném pořadí jako výmaz: souběžný výmaz počká na konec zápisu a jeho
 * data uklidí, nebo zápis počká na výmaz a odmítne se. Sloučený člověk zápis neodmítne, platí výsledný.
 */
final class UnerasedMessage
{
    /**
     * Zpráva pro úpravu, zamčená `FOR NO KEY UPDATE`.
     *
     * @throws Rejection
     * @throws ModelNotFoundException zpráva ve firmě nikdy nebyla
     */
    public static function lock(string $messageId): RoomMessage
    {
        return self::guarded($messageId, fn (): RoomMessage => LockedAggregate::find(RoomMessage::class, $messageId));
    }

    /**
     * Zpráva, na kterou zápis odkáže (soubor, příloha), zamčená `FOR SHARE`.
     *
     * @throws Rejection
     * @throws ModelNotFoundException zpráva ve firmě nikdy nebyla
     */
    public static function share(string $messageId): RoomMessage
    {
        return self::guarded($messageId, fn (): RoomMessage => AggregateLookup::shared(RoomMessage::class, $messageId));
    }

    /**
     * @param  Closure(): RoomMessage  $lock
     *
     * @throws Rejection
     * @throws ModelNotFoundException
     */
    private static function guarded(string $messageId, Closure $lock): RoomMessage
    {
        try {
            self::refuseErased(AggregateLookup::find(RoomMessage::class, $messageId));
            $message = $lock();
        } catch (ModelNotFoundException $missing) {
            throw self::wasStored($messageId) ? UnmergedPerson::erased() : $missing;
        }
        // Znovu pod zámkem zprávy: než se zamkla, mohla se přesunout do místnosti jiného člověka.
        self::refuseErased($message);

        return $message;
    }

    /** @throws Rejection */
    private static function refuseErased(RoomMessage $message): void
    {
        $answered = $message->reply_to_id === null ? null : RoomMessage::query()->whereKey($message->reply_to_id)->value('author_person_id');
        $people = array_filter([$message->author_person_id, $answered, RoomCustomer::of($message->room_id)], is_string(...));
        foreach (UnmergedPerson::shareCurrentMany(array_values($people)) as $person) {
            UnmergedPerson::refuseErased($person);
        }
    }

    /** Byla zpráva ve firmě uložená? Zprávy maže jen výmaz člověka, takže uložená a chybějící je vymazaná. */
    private static function wasStored(string $messageId): bool
    {
        $events = app(EventLog::class);

        return Str::isUuid($messageId)
            && ($events->latest(MessageReceived::class, strtolower($messageId)) ?? $events->latest(MessageQueued::class, strtolower($messageId))) !== null;
    }
}

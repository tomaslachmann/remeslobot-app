<?php

namespace App\Domain\Rooms\PersonErasure;

use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\Builder;

/**
 * Zprávy, které si firma vyměnila s člověkem: ty, které psal, a odpovědi na ně, i v místnosti jiného zákazníka, kde
 * je výmaz nechává jako řádek bez obsahu ({@see RoomsErasureStep}). Komu odpověď patří, říká {@see Addressee}.
 */
final class ExchangedMessages
{
    /**
     * @param  non-empty-list<string>  $personIds
     * @return Builder<RoomMessage>
     */
    public static function of(array $personIds): Builder
    {
        return RoomMessage::query()->where(fn (Builder $message) => $message->whereIn('author_person_id', $personIds)
            ->orWhereIn('reply_to_id', RoomMessage::query()->whereIn('author_person_id', $personIds)->select('id')));
    }
}

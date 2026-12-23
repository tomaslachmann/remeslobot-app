<?php

namespace App\Domain\Rooms\PersonErasure;

use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\Builder;

/**
 * Zprávy, které si firma vyměnila s člověkem: ty, které psal, a odpovědi na ně, i v místnosti jiného zákazníka, kde
 * je výmaz nechává jako řádek bez obsahu ({@see RoomsErasureStep}).
 *
 * TODO(#1569): po sloučení #2272, který krok místností mění, použít i v něm místo jeho vlastního `exchanged()`.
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

    /** Psal zprávu nebo tu, na kterou odpovídá, člověk, jehož údaje jsou vymazané? */
    public static function withErased(RoomMessage $message): bool
    {
        return RoomMessage::query()->whereKey(array_filter([$message->id, $message->reply_to_id]))
            ->whereHas('author', fn ($author) => $author->whereNotNull('erased_at'))->exists();
    }
}

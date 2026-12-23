<?php

namespace App\Domain\Rooms\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Files\MessageAttachments;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\LocksBeforeErasure;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\Rooms\Actions\ReceiveMessage;
use App\Domain\Rooms\EmailThreads\RecordInboundEmail;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use Illuminate\Database\Eloquent\Builder;

/**
 * Krok výmazu člověka pro místnosti a zprávy (#1569).
 *
 * - Z jeho místnosti, z místností do něj sloučených a z místností bez člověka, které mu řemeslník přiřadil, zmizí všechny
 *   zprávy obou směrů, i zařazené: ty už neodejdou. Prázdné místnosti zůstanou, odkazují na ně karty a tahy a stráž
 *   `closed_subject` podle nich pozná, že není komu psát. Přiřazená místnost ztratí klíč rozhovoru, takže další zpráva
 *   z téhož rozhovoru založí novou.
 * - V místnosti jiného zákazníka, kam psal jako kontaktní osoba (#137), jeho zprávy a odpovědi na ně zůstanou jako řádek
 *   bez obsahu ({@see self::ERASED_BODY}); zařazená odpověď se stáhne. Smazat řádek nejde: kurzor tahu ukazuje na zprávu
 *   ({@see RoomTimeline}) a místnost živého zákazníka by po něm další zprávu nedostala.
 *
 * Zámky místností jdou hned po lidech, před zámky ostatních kroků ({@see LocksBeforeErasure}). Příjem ({@see ReceiveMessage})
 * a zařazení (`QueueMessage`), které na výmaz čekaly, se odmítnou kódem `person_erased`, stejně jako vlákno, soubor
 * a příloha ke zprávě, které výmaz vzal obsah nebo ji smazal ({@see UnerasedMessage}).
 *
 * Přílohy se od zpráv odeberou před jejich smazáním ({@see MessageAttachments}); zprávu s přílohou by databáze smazat
 * nedovolila. Předmět a vlákno příchozího e-mailu zmizí ze zprávy i ze vstupu příkazu, který je zapsal
 * ({@see RecordInboundEmail}, #1570).
 *
 * TODO(#1569): soubory a nahrávky zpráv v úložišti. Soubor po odebrání přílohy zůstává se subjektem „zpráva“, i u zprávy,
 * která po výmazu zůstala bez obsahu v místnosti jiného zákazníka (tam se dál počítá k zakázce, `StoredFiles::jobImageCount()`).
 * Díl souborů smaže soubor se subjektem „zpráva“, který už u té zprávy není přiložený (událost `attachment.removed`), nebo
 * k ní přiložit nešel; hledat jen smazané zprávy nestačí.
 */
final readonly class RoomsErasureStep implements ErasureStep, LocksBeforeErasure
{
    /** Text, který v místnosti jiného zákazníka zůstane místo obsahu zprávy. */
    public const string ERASED_BODY = 'Text zprávy je smazaný.';

    public function name(): string
    {
        return 'rooms';
    }

    /** Po zámku se místnosti čtou znovu, dokud nějaká přibývá: zpráva se mezitím mohla přesunout do jiné. */
    public function lock(ActionContext $context, array $personIds): void
    {
        $locked = [];
        while (($rooms = self::rooms($personIds)->whereNotIn('id', $locked)->get()->all()) !== []) {
            RoomRecords::lockMany($context, array_values($rooms));
            $locked = [...$locked, ...array_column($rooms, 'id')];
        }
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $own = self::ownRooms($personIds)->pluck('id')->all();
        $messages = array_map(fn (RoomMessage $message): string => $message->id, [
            ...array_values(RoomMessage::query()->whereIn('room_id', $own)->get(['id'])->all()),
            ...array_values(self::exchanged($personIds)->get(['id'])->all()),
        ]);
        MessageAttachments::detachAll($context, $messages);
        InvocationInput::redact($context, RecordInboundEmail::class, ['messageId' => $messages]);
        RoomMessage::query()->whereIn('room_id', $own)->delete();
        Room::query()->whereIn('id', $own)->whereNotNull('conversation_key')->update(['conversation_key' => null]);

        self::exchanged($personIds)->update([
            'body' => self::ERASED_BODY,
            'subject' => null,
            'email_message_id' => null,
            'email_references' => null,
            'quarantine' => null,
            'claims' => null,
            'excluded_from_turn' => true,
        ]);
        // Až po přepsání textu, které řádky zamkne: „Poslat znovu“ místnost nezamyká a nový pokus, na který se tu čekalo, už stažení uvidí.
        StatusChange::withdrawQueued($context, self::exchanged($personIds), UnmergedPerson::ERASED);
    }

    /**
     * Místnosti lidí `$personIds` a místnosti, které do nich vedou; přesměrování má jeden krok (`MoveMessages::redirect()`).
     *
     * @param  non-empty-list<string>  $personIds
     * @return Builder<Room>
     */
    private static function ownRooms(array $personIds): Builder
    {
        return Room::query()->where(fn (Builder $room) => $room->whereIn('person_id', $personIds)
            ->orWhereIn('assigned_room_id', Room::query()->whereIn('person_id', $personIds)->select('id')));
    }

    /**
     * Všechny místnosti, ve kterých krok něco mění.
     *
     * @param  non-empty-list<string>  $personIds
     * @return Builder<Room>
     */
    private static function rooms(array $personIds): Builder
    {
        return Room::query()->where(fn (Builder $room) => $room->whereIn('id', self::ownRooms($personIds)->select('id'))
            ->orWhereIn('id', self::exchanged($personIds)->select('room_id')));
    }

    /**
     * Zprávy, které psali lidé `$personIds`, a odpovědi na ně (komu odpověď patří, říká {@see Addressee}).
     *
     * @param  non-empty-list<string>  $personIds
     * @return Builder<RoomMessage>
     */
    private static function exchanged(array $personIds): Builder
    {
        return RoomMessage::query()->where(fn (Builder $message) => $message->whereIn('author_person_id', $personIds)
            ->orWhereIn('reply_to_id', RoomMessage::query()->whereIn('author_person_id', $personIds)->select('id')));
    }
}

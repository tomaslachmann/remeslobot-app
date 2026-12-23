<?php

namespace App\Domain\Exports\Parts\Messages;

use App\Domain\Actions\Actor;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\Files\StoredFiles;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Rozhovory firmy se zákazníky (#1622): místnosti `rooms.json` a zprávy v nich `messages.json`. Zpráva tu je jako
 * v historii místnosti v aplikaci, i nedoručená a stažená se svým stavem; zpráva, kterou řemeslník vrátil dřív, než
 * odešla, ne ({@see OutboundStatus::retracted()}). Text je uložený text: místo odkazu do portálu má zástupné místo,
 * adresu s tokenem export nerozvíjí ({@see MessageLinks}). Co ze zprávy vzala karanténa a tvrzení Báry, jsou vnitřní
 * záznamy a v archivu nejsou.
 *
 * Zpráv jsou tisíce, proto oba soubory jdou na disk po dávkách ({@see RecordsFile::chunks()}).
 *
 * Výmaz člověka (#296) zprávy z databáze zatím nemaže, proto je vynechá tahle část: všechno z jeho místnosti, co psal
 * jinam, co se týká jeho zakázky, a odpovědi na to.
 * TODO(#1569): až zprávy a místnosti smaže krok výmazu, {@see self::withoutErased()} i podmínka u místností odsud
 * zmizí. Zprávu vymazaného v místnosti bez člověka (skryté číslo) odsud poznat nejde, ke člověku ji nic neváže.
 */
final readonly class MessagesPart implements ExportPart
{
    /** Druhy záznamů v adresách jako data, ne přes třídy druhů z cizí domény (#538); hlídá je test části. */
    private const string ROOMS = 'rooms';

    private const string PEOPLE = 'people';

    private const string JOBS = 'jobs';

    public function name(): string
    {
        return 'messages';
    }

    public function title(): string
    {
        return 'Zprávy';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $archive->addText('rooms.json', (new RecordsFile($system))->add(
            // Přesměrovaná místnost je prázdná, její zprávy jsou v té, do které vede.
            fn () => Room::query()->whereNull('assigned_room_id')
                ->where(fn (Builder $room) => $room->whereNull('person_id')->orWhereNotIn('person_id', self::erasedPeople())),
            fn (Collection $rooms, Timezone $timezone): array => array_values($rooms->map(fn (Room $room) => [
                'address' => RecordsFile::address(self::ROOMS, $room->id),
                'person' => RecordsFile::address(self::PEOPLE, $room->person_id),
                'created_at' => RecordsFile::instant($room->created_at, $timezone),
            ])->all()),
        )->chunks());

        $archive->addText('messages.json', (new RecordsFile($system))->add(
            fn () => self::withoutErased(RoomMessage::query())
                ->where(fn (Builder $message) => $message->whereNull('status')->orWhereNotIn('status', OutboundStatus::retracted())),
            function (Collection $messages, Timezone $timezone): array {
                $files = StoredFiles::attachedTo(array_values($messages->map(fn (RoomMessage $message) => $message->id)->all()));
                $members = TradesmanProfile::accountNames(array_values(array_unique(array_filter($messages->map(fn (RoomMessage $message) => $message->author_user_id)->all(), is_string(...)))));

                return array_values($messages->map(fn (RoomMessage $message) => self::record($message, $files[$message->id] ?? [], $members[(string) $message->author_user_id] ?? null, $timezone))->all());
            },
        )->chunks());
    }

    /**
     * @param  list<string>  $fileIds
     * @return array<string, mixed>
     */
    private static function record(RoomMessage $message, array $fileIds, ?string $member, Timezone $timezone): array
    {
        return [
            // Odchozí zpráva má adresu ze Šuplíku (`outbound_messages/…`), příchozí stejně podle směru.
            'address' => RecordsFile::address("{$message->direction->value}_messages", $message->id),
            'room' => RecordsFile::address(self::ROOMS, $message->room_id),
            'job' => RecordsFile::address(self::JOBS, $message->job_id),
            'direction' => $message->direction->value,
            'channel' => $message->channel,
            'written_by' => $message->author_kind->value,
            'person' => RecordsFile::address(self::PEOPLE, $message->author_person_id),
            'member' => $member,
            'subject' => $message->subject,
            'body' => $message->body,
            // TODO(#1622): až budou v exportu soubory, `file_ids` povedou na soubory v archivu.
            'file_ids' => $fileIds,
            // Odpovídá se jen na příchozí zprávu.
            'reply_to' => RecordsFile::address('inbound_messages', $message->reply_to_id),
            'status' => $message->status?->value,
            'delivered_at' => RecordsFile::instant($message->delivered_at, $timezone),
            'read_at' => RecordsFile::instant($message->read_at, $timezone),
            'created_at' => RecordsFile::instant($message->created_at, $timezone),
        ];
    }

    /**
     * Zprávy bez těch, které patří vymazanému člověku, a bez odpovědí na ně. Sloučené lidi řešit nemusí: sloučení
     * přepíše autora i místnost na výsledného člověka.
     *
     * @param  Builder<RoomMessage>  $messages
     * @return Builder<RoomMessage>
     */
    private static function withoutErased(Builder $messages): Builder
    {
        $erased = fn (): Builder => RoomMessage::query()->select('id')->where(fn (Builder $message) => $message
            ->whereIn('room_id', Room::query()->whereIn('person_id', self::erasedPeople())->select('id'))
            ->orWhereIn('author_person_id', self::erasedPeople())
            ->orWhereIn('job_id', Job::query()->whereIn('customer_person_id', self::erasedPeople())->select('id')));

        return $messages->whereNotIn('id', $erased())
            ->where(fn (Builder $message) => $message->whereNull('reply_to_id')->orWhereNotIn('reply_to_id', $erased()));
    }

    /** @return Builder<Person> ID vymazaných lidí firmy */
    private static function erasedPeople(): Builder
    {
        return Person::query()->whereNotNull('erased_at')->select('id');
    }
}

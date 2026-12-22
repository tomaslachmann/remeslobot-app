<?php

namespace App\Domain\Rooms\Unassignment;

use App\Domain\Actions\Rejection;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use Illuminate\Database\Eloquent\Builder;

/**
 * Co vrácení přiřazení udělá se zprávami: které se vrátí, které už odešly přiřazenému člověku a které odpovědi se
 * zastaví. Jediný výběr pro vrácení ({@see UnassignRoom}, pod zámkem) i pro náhled před potvrzením
 * ({@see UnassignmentPreview}, bez zámku, #479), ať řemeslník potvrzuje přesně to, co se stane.
 *
 * Zná jen odpovědi na vracené zprávy. Odpovědi na vlastní zprávy přiřazeného člověka, které psal tah s vracenou
 * historií, zastaví až konzument události po vrácení a v přehledu nejsou.
 */
final readonly class ReturnedMessages
{
    /** Aplikace podle něj pozná, že přiřazení mezitím vrátil někdo jiný (#479). */
    public const string NOT_ASSIGNED = 'room_not_assigned';

    /**
     * @param  list<string>  $rooms  místnosti přiřazeného člověka ({@see RoomRedirect::personRooms()})
     * @param  int  $moved  kolik vracených zpráv je vidět v historii
     * @param  list<string>  $sent  odešly přiřazenému člověku z některé z jeho místností
     * @param  list<string>  $possiblySent  možná odešly: předávají se, nebo poskytovatel neodpověděl
     * @param  list<RoomMessage>  $withdrawn  zařazené odpovědi Báry na vracené vstupy
     * @param  list<string>  $outbound  všechny odchozí zprávy navázané na vrácení
     */
    private function __construct(
        private Room $source,
        private Room $target,
        private array $rooms,
        private int $moved,
        public array $sent,
        public array $possiblySent,
        public array $withdrawn,
        public array $outbound,
    ) {}

    /**
     * Místnost, jejíž přiřazení vrátit jde. Místnost s člověkem a přesměrováním je místnost sloučeného (#1112):
     * vrátit ji nejde, zprávy by se vrátily sloučenému. Odmítne ji stráž `person_merged` s výsledným člověkem (#1113),
     * bez zámku člověka: přesměrování místnosti člověka zapisuje jen sloučení pod zámkem téže místnosti, takže je po
     * něm už potvrzené.
     *
     * @throws Rejection
     */
    public static function requireAssigned(Room $source): void
    {
        if ($source->assigned_room_id === null) {
            throw new Rejection(self::NOT_ASSIGNED, 'Tato místnost nemá přiřazeného člověka.');
        }
        if ($source->person_id !== null) {
            UnmergedPerson::find($source->person_id);
        }
    }

    /**
     * Odchozí zprávy navázané na vracenou místnost. Odpověď bez původu vznikla v cíli, odpověď s původem v některé
     * z místností přiřazeného v místnosti člověka, který se do něj později sloučil: vracené místnosti nepatří.
     * S `$lock` zamčené do konce transakce: stav může změnit výsledek od poskytovatele i bez zámku místnosti.
     */
    public static function of(Room $source, Room $target, bool $lock): self
    {
        $rooms = RoomRedirect::personRooms($target);
        $inputs = RoomMessage::query()->where('room_id', $target->id)->where('origin_room_id', $source->id)
            ->where('direction', MessageDirection::Inbound)->select('id');
        $messages = RoomMessage::query()->where('room_id', $target->id)->where('direction', MessageDirection::Outbound)
            ->where(fn (Builder $query) => $query->where('origin_room_id', $source->id)->orWhereIn('reply_to_id', $inputs))
            ->orderBy('id')->when($lock, fn (Builder $query) => $query->lock('for no key update'))->get();

        $sent = $possiblySent = $withdrawn = $outbound = [];
        foreach ($messages as $message) {
            $outbound[] = $message->id;
            $written = $message->origin_room_id === null || in_array($message->origin_room_id, $rooms, true);
            if ($written && $message->status === OutboundStatus::Queued && $message->author_kind === AuthorKind::Assistant) {
                $withdrawn[] = $message;
            } elseif ($written || in_array($message->dispatched_room_id, $rooms, true)) {
                if (in_array($message->status, OutboundStatus::reached(), true)) {
                    $sent[] = $message->id;
                } elseif (in_array($message->status, OutboundStatus::left(), true)) {
                    $possiblySent[] = $message->id;
                }
            }
        }

        // Počet jako u přiřazení: zprávu, kterou řemeslník vzal zpět, v historii nevidí. Vrátí se i ona.
        $moved = self::returningFrom($source, $target, $rooms)
            ->where(fn (Builder $query) => $query->whereNull('status')->orWhereNotIn('status', OutboundStatus::retracted()))->count();

        return new self($source, $target, $rooms, $moved, $sent, $possiblySent, $withdrawn, $outbound);
    }

    /**
     * Zprávy, které se vrátí do původní místnosti. V cíli zůstane jen to, co přiřazenému člověku
     * skutečně odešlo; historie z původní místnosti i neodeslané se vrací.
     *
     * @return Builder<RoomMessage>
     */
    public function returning(): Builder
    {
        return self::returningFrom($this->source, $this->target, $this->rooms);
    }

    /**
     * @param  list<string>  $rooms
     * @return Builder<RoomMessage>
     */
    private static function returningFrom(Room $source, Room $target, array $rooms): Builder
    {
        return RoomMessage::query()->where('room_id', $target->id)->where('origin_room_id', $source->id)
            ->where(fn (Builder $query) => $query->whereNull('dispatched_room_id')->orWhereNotIn('dispatched_room_id', $rooms)->orWhereIn('status', OutboundStatus::dropped()));
    }

    /** @return array{room_id: string, target_room_id: string, moved_count: int, sent_ids: list<string>, possibly_sent_ids: list<string>, withdrawn_ids: list<string>} */
    public function summary(): array
    {
        return [
            'room_id' => $this->source->id,
            'target_room_id' => $this->target->id,
            'moved_count' => $this->moved,
            'sent_ids' => $this->sent,
            'possibly_sent_ids' => $this->possiblySent,
            'withdrawn_ids' => array_map(fn (RoomMessage $message) => $message->id, $this->withdrawn),
        ];
    }
}

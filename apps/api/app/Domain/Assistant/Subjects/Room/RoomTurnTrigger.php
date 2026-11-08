<?php

namespace App\Domain\Assistant\Subjects\Room;

use App\Domain\Assistant\FollowUp\UndeliveredFollowUps;
use App\Domain\Assistant\Internal\TurnCursor;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Events\Consumer;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Events\StartsRoomTurn;

/**
 * Událost, která o tah žádá ({@see StartsRoomTurn}: příchozí zpráva, vrácení přiřazení se
 * zastavenou odpovědí), spustí tah parťáka (návrh §1.3): konzument logu pošle job tahu nad
 * místností v režimu, který kanál vstupu obsluhuje. Kanál bez režimu (hovor) tah nespouští. Job
 * pro každou událost: tah vezme všechny nezodpovězené, ostatní joby nic nenajdou.
 *
 * Job jde do fronty v transakci konzumenta, ne po commitu: fronta `database` je na stejném
 * spojení, takže kurzor i job se zapíšou spolu, nebo vůbec, a pád mezi nimi zprávu neztratí.
 * Kdyby fronta byla jinde, job může běžet dřív než commit kurzoru; to nevadí, zpráva sama je
 * commitnutá dřív, než ji konzument vidí.
 */
final readonly class RoomTurnTrigger implements Consumer
{
    public function __construct(
        private TurnModes $modes,
        private EventTypes $types,
        private TurnCursor $cursor,
        private UndeliveredFollowUps $undelivered,
    ) {}

    public function name(): string
    {
        return 'assistant.room_turns';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $type = $this->types->named($event->type);
        $start = $type instanceof StartsRoomTurn ? $type->roomTurn($event) : null;

        if ($start === null) {
            return;
        }
        $modes = [];
        foreach ($start->channels as $channel) {
            $mode = $this->modes->forSource($channel);
            if ($mode !== null) {
                $modes[$mode->name()] = $mode;
            }
        }

        foreach ($modes as $mode) {
            if ($start->reopenedInputIds !== []) {
                $this->cursor->reopen($event->companyId, $mode->mode(), RoomTurnSubject::NAME, $start->roomId, $start->reopenedInputIds);
                $this->undelivered->replyWithdrawn($event->companyId, $mode->mode(), $start->roomId, $start->reopenedInputIds);
            }
            dispatch(new RunAssistantTurn($event->companyId, RoomTurnSubject::NAME, $start->roomId, $mode->mode()));
        }
    }
}

<?php

namespace App\Domain\Assistant\Subjects\Room;

use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\Events\MessageReceived;

/**
 * Příchozí zpráva místnosti spustí tah parťáka (návrh §1.3): konzument logu pošle job tahu nad
 * místností v režimu, který kanál zprávy obsluhuje. Kanál bez režimu (hovor) tah nespouští. Job
 * pro každou zprávu: tah vezme všechny nezodpovězené, ostatní joby nic nenajdou.
 *
 * Job jde do fronty v transakci konzumenta, ne po commitu: fronta `database` je na stejném
 * spojení, takže kurzor i job se zapíšou spolu, nebo vůbec, a pád mezi nimi zprávu neztratí.
 * Kdyby fronta byla jinde, job může běžet dřív než commit kurzoru; to nevadí, zpráva sama je
 * commitnutá dřív, než ji konzument vidí.
 */
final readonly class RoomTurnTrigger implements Consumer
{
    public function __construct(private TurnModes $modes) {}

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
        if (! $event->is(MessageReceived::class)) {
            return;
        }
        /** @var array{room_id: string, channel: string} $payload schéma typu události */
        $payload = $event->payload;
        $mode = $this->modes->forSource($payload['channel']);

        if ($mode !== null) {
            dispatch(new RunAssistantTurn($event->companyId, RoomTurnSubject::NAME, $payload['room_id'], $mode->mode()));
        }
    }
}

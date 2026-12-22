<?php

namespace App\Domain\Calendar\Events;

use App\Domain\Events\Schema\Field;
use App\Domain\Events\TellsConversation;

/**
 * Řemeslník má v nějaký čas obsazeno: řekl to větou (#313), nebo si v aplikaci nechal volné okno pro sebe (#610).
 * O tom druhém se Bára dozví z rozhovoru ({@see TellsConversation}); co zapsala sama, ví z výsledku nástroje.
 * Verze 2 nese čas od–do s posunem pásma firmy; důvod do události nepatří a nikde se neukládá.
 */
final class BusyTimeRecorded implements TellsConversation
{
    public function name(): string
    {
        return 'calendar.busy_time_recorded';
    }

    public function version(): int
    {
        return 2;
    }

    public function aggregate(): string
    {
        return 'busy_time';
    }

    public function payload(): array
    {
        return ['membership_id' => Field::id(), 'starts_at' => Field::instant(), 'ends_at' => Field::instant()];
    }

    /** Verze 1 čas nemá a bez něj není co říct. `entry_id` je vstup `cancel_calendar_entry`, volno jde zrušit bez hledání. Vlastníka fakta neuvádějí: obsazeno si zapisuje člen jen sám sobě. */
    public function toldFacts(array $events): array
    {
        $told = [];
        foreach ($events as $event) {
            if ($event->version >= 2) {
                $told[$event->id] = ['action' => 'busy_time_recorded', 'entry_id' => $event->aggregateId, 'starts_at' => $event->payload['starts_at'], 'ends_at' => $event->payload['ends_at']];
            }
        }

        return $told;
    }
}

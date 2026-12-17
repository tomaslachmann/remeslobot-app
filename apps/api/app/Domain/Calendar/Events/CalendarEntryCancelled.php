<?php

namespace App\Domain\Calendar\Events;

use App\Domain\Calendar\Entries\CalendarEntryKind;
use App\Domain\Events\Cueing;
use App\Domain\Events\CueSubject;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\StoredEvent;

/**
 * Řemeslník zrušil obsazení nebo nepřítomnost zapsanou větou (#1478). Agregát je zrušený záznam: jeho `id` je
 * stejné jako v události o zápisu (`calendar.busy_time_recorded`, `calendar.absence_recorded`), takže jde dohledat,
 * že existoval, a událost nese druh a čas zrušeného záznamu jako okamžiky v unixových sekundách (u nepřítomnosti od
 * půlnoci prvního dne do půlnoci dne návratu v pásmu firmy). Důvod a volný text do ní nepatří a nikde se neukládají.
 * Podnět nad firmou je jen u druhu, který to o sobě řekne ({@see CalendarEntryKind::cancellationWakesAssistant()}, #1610: zrušená nepřítomnost); zrušené obsazení Báru nebudí.
 */
final class CalendarEntryCancelled implements Cueing
{
    public function name(): string
    {
        return 'calendar.entry_cancelled';
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'calendar_entry';
    }

    public function payload(): array
    {
        return ['membership_id' => Field::id(), 'entry_kind' => Field::code(), 'starts_unix' => Field::integer(), 'ends_unix' => Field::integer()];
    }

    public function cueSubject(StoredEvent $event): ?CueSubject
    {
        /** @var iterable<CalendarEntryKind> $kinds */
        $kinds = app()->tagged(CalendarEntryKind::TAG);
        foreach ($kinds as $kind) {
            if ($kind->name() === ($event->payload['entry_kind'] ?? null)) {
                return $kind->cancellationWakesAssistant() ? CueSubject::company($event->companyId) : null;
            }
        }

        return null;
    }
}

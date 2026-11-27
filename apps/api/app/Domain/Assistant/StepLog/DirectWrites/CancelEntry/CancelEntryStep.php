<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\CancelEntry;

use App\Domain\Assistant\StepLog\DirectWrites\PeriodStep;
use App\Domain\Assistant\Tools\CancelCalendarEntry\CancelCalendarEntryTool;
use App\Domain\Calendar\Entries\CalendarEntryKind;
use App\Domain\Steps\StepChange;

/**
 * Zrušení záznamu v kalendáři (`cancel_calendar_entry`, #1478) jako krok v deníku: co se zrušilo (`busy_time_cancelled`,
 * `absence_cancelled`: druh záznamu a `_cancelled`) a jaký čas blokoval. Krok vznikne jen při skutečném zrušení; už
 * zrušený záznam, vnější kalendář a neznámé id nic nezměnily.
 */
final class CancelEntryStep extends PeriodStep
{
    public function name(): string
    {
        return CancelCalendarEntryTool::NAME;
    }

    /** @param  array<string, mixed>  $data */
    protected function change(array $data): ?StepChange
    {
        $kind = $data['entry_kind'] ?? null;

        return ($data['outcome'] ?? null) === CalendarEntryKind::CANCELLED && is_string($kind) ? StepChange::tryFrom("{$kind}_cancelled") : null;
    }
}

<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\CancelEntry;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteStep;
use App\Domain\Assistant\Tools\CancelCalendarEntry\CancelCalendarEntryTool;
use App\Domain\Calendar\Entries\CalendarEntryKind;
use App\Domain\Company\Company;
use App\Domain\Steps\StepChange;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Zrušení záznamu v kalendáři (`cancel_calendar_entry`, #1478) jako krok v deníku: co se zrušilo (`busy_time_cancelled`,
 * `absence_cancelled`: druh záznamu a `_cancelled`) a jaký čas blokoval (`period`). Krok vznikne jen při skutečném zrušení;
 * už zrušený záznam, vnější kalendář a neznámé id nic nezměnily.
 */
final readonly class CancelEntryStep implements DirectWriteStep
{
    public function name(): string
    {
        return CancelCalendarEntryTool::NAME;
    }

    public function result(Result $result, AssistantTurn $turn): ?array
    {
        $data = $result->data;
        $change = is_string($data['entry_kind'] ?? null) ? StepChange::tryFrom("{$data['entry_kind']}_cancelled") : null;
        if (($data['outcome'] ?? null) !== CalendarEntryKind::CANCELLED || $change === null || ! is_int($data['starts_unix'] ?? null) || ! is_int($data['ends_unix'] ?? null)) {
            return null;
        }
        $during = new TimeRange(CarbonImmutable::createFromTimestampUTC($data['starts_unix']), CarbonImmutable::createFromTimestampUTC($data['ends_unix']));

        return ['change' => $change->value, 'period' => IsoTimeRange::toFieldsIn($during, Company::current()->timezone)];
    }
}

<?php

namespace App\Domain\Exports\Parts\Calendar;

use App\Domain\Actions\Actor;
use App\Domain\Calendar\Stored\Absence\MemberAbsence;
use App\Domain\Calendar\Stored\BusyTime\MemberBusyTime;
use App\Domain\Company\Membership;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Collection;

/**
 * Obsazeno a nepřítomnosti členů firmy (#1621), `calendar.json`: napřed obsazené časy, pak nepřítomnosti, i ukončené.
 * Nepřítomnost je ve dnech firmy, `return_date` je první den, kdy člen zase je. Důvod se neukládá, takže tu není.
 */
final readonly class CalendarPart implements ExportPart
{
    public function name(): string
    {
        return 'calendar';
    }

    public function title(): string
    {
        return 'Obsazeno a nepřítomnosti';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $archive->addText('calendar.json', (new RecordsFile($system))->add(
            fn () => MemberBusyTime::query(),
            function (Collection $busyTimes, Timezone $timezone): array {
                $members = self::members($busyTimes->map(fn (MemberBusyTime $busy) => $busy->membership_id)->all());

                return array_values($busyTimes->map(fn (MemberBusyTime $busy) => [
                    'address' => RecordsFile::address('busy_times', $busy->id),
                    'kind' => 'busy_time',
                    'member' => $members[$busy->membership_id] ?? null,
                    'source' => $busy->source,
                    ...IsoTimeRange::toFieldsIn($busy->during(), $timezone),
                ])->all());
            },
        )->add(
            fn () => MemberAbsence::query(),
            function (Collection $absences): array {
                $members = self::members($absences->map(fn (MemberAbsence $absence) => $absence->membership_id)->all());

                return array_values($absences->map(fn (MemberAbsence $absence) => [
                    'address' => RecordsFile::address('absences', $absence->id),
                    'kind' => 'absence',
                    'member' => $members[$absence->membership_id] ?? null,
                    'state' => $absence->state,
                    'first_day' => $absence->first_day,
                    'return_date' => $absence->return_date,
                ])->all());
            },
        )->json());
    }

    /**
     * Jména členů podle ID členství; člen bez jména v seznamu chybí.
     *
     * @param  array<array-key, string>  $membershipIds
     * @return array<string, string>
     */
    private static function members(array $membershipIds): array
    {
        /** @var array<string, string> $users */
        $users = Membership::query()->whereKey(array_values(array_unique($membershipIds)))->pluck('user_id', 'id')->all();
        $names = TradesmanProfile::accountNames(array_values($users));

        return array_filter(array_map(fn (string $userId) => $names[$userId] ?? null, $users), is_string(...));
    }
}

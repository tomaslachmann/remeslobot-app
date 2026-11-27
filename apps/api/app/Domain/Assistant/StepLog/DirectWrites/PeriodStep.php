<?php

namespace App\Domain\Assistant\StepLog\DirectWrites;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Company\Company;
use App\Domain\Steps\StepChange;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Společný základ kroků za zápisy, které se týkají času (obsazeno, nepřítomnost, zrušení záznamu v kalendáři, #1606):
 * výsledek kroku je `change` a `period`, čas z `starts_unix` a `ends_unix` ve výsledku příkazu. Modul určuje jen, jaká
 * je to změna ({@see change()}); bez ní (příkaz nic nezměnil) krok nevznikne.
 */
abstract class PeriodStep implements DirectWriteStep
{
    /**
     * Změna, kterou příkaz s výsledkem `$data` udělal, nebo `null`, když krok vznikat nemá.
     *
     * @param  array<string, mixed>  $data
     */
    abstract protected function change(array $data): ?StepChange;

    final public function result(Result $result, AssistantTurn $turn): ?array
    {
        $data = $result->data;
        $change = $this->change($data);
        if ($change === null || ! is_int($data['starts_unix'] ?? null) || ! is_int($data['ends_unix'] ?? null)) {
            return null;
        }
        $during = new TimeRange(CarbonImmutable::createFromTimestampUTC($data['starts_unix']), CarbonImmutable::createFromTimestampUTC($data['ends_unix']));

        return ['change' => $change->value, 'period' => IsoTimeRange::toFieldsIn($during, Company::current()->timezone)];
    }
}

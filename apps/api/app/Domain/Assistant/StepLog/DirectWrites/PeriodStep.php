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
 * výsledek kroku je `change` a `period`, čas z `starts_unix` a `ends_unix` ve výsledku příkazu. Zápis, který čas mění
 * (přesun, review #1929 L1), vrací i dřívější čas v `previous_starts_unix` a `previous_ends_unix` a krok ho nese jako
 * `previous_period`. Modul určuje jen, jaká je to změna ({@see change()}); bez ní (příkaz nic nezměnil) krok nevznikne.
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
        $period = self::period($data['starts_unix'] ?? null, $data['ends_unix'] ?? null);
        if ($change === null || $period === null) {
            return null;
        }
        $previous = self::period($data['previous_starts_unix'] ?? null, $data['previous_ends_unix'] ?? null);

        return ['change' => $change->value, 'period' => $period, ...($previous === null ? [] : ['previous_period' => $previous])];
    }

    /** @return array{starts_at: string, ends_at: string}|null od–do v pásmu firmy, když jsou oba okamžiky */
    private static function period(mixed $starts, mixed $ends): ?array
    {
        if (! is_int($starts) || ! is_int($ends)) {
            return null;
        }
        $during = new TimeRange(CarbonImmutable::createFromTimestampUTC($starts), CarbonImmutable::createFromTimestampUTC($ends));

        return IsoTimeRange::toFieldsIn($during, Company::current()->timezone);
    }
}

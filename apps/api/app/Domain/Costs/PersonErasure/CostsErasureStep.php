<?php

namespace App\Domain\Costs\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Events\CostCorrected;
use App\Domain\Costs\Events\CostRecorded;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use Illuminate\Support\Facades\DB;

/**
 * Krok výmazu člověka pro náklady (#1569, ADR 0040): nákladům u jeho zakázek zmizí popis, volná slova řemeslníka,
 * která zákazníka můžou jmenovat. Náklad sám zůstane se zakázkou, částkou, datem, dodavatelem, účtenkou i jejími
 * položkami: je to podklad pro účetní a o zákazníkovi nic neříká. Zrušený náklad ztratí popis taky. Režie (náklad
 * bez zakázky) se nemění. Popis zmizí i ze vstupů příkazů, které ho zapsaly nebo opravily (#1570), a to i u nákladu,
 * který mezitím přešel k jiné zakázce ({@see CostCorrected}): z textu nejde poznat, komu patřil. U zakázky, která sama
 * přešla na jiného zákazníka, zmizí ze vstupů z doby, kdy byla vymazaného ({@see JobTenures}), a z nákladu, který u ní je
 * dál, jen popis, který v té době vznikl a nikdo ho od té doby neopravil.
 *
 * Zápis popisu k zakázce drží jejího zákazníka zamčeného ({@see RecordCost::assertValues()}), takže se během výmazu
 * nevrátí. Zakázky se zamykají před náklady ({@see JobCustomer::lockJobsOf()}, přepsané už krok zakázek předem); oprava
 * nákladu drží stejné pořadí ({@see CorrectCost}).
 */
final readonly class CostsErasureStep implements ErasureStep
{
    public function __construct(private EventLog $events, private JobTenures $tenures) {}

    public function name(): string
    {
        return 'costs';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $jobIds = JobCustomer::lockJobsOf($personIds);
        DB::table('costs')->whereIn('job_id', $jobIds)->whereNotNull('description')
            ->update(['description' => null, 'updated_at' => now(), 'version' => DB::raw('version + 1')]);

        foreach ($this->tenures->ofPersons($personIds) as $tenure) {
            $costIds = [];
            foreach ($tenure->jobIds as $jobId) {
                $moves = $this->moves($jobId);
                $costIds = [...$costIds, ...self::costsAtEnd($moves, $jobId, $tenure->period), ...self::movedAway($moves, $jobId, $tenure->period)];
            }
            $this->forgetDescribed(array_values(array_diff($tenure->jobIds, $jobIds)), $costIds, $tenure->period);
            InvocationInput::redact($context, RecordCost::class, ['jobId' => $tenure->jobIds], ['cost_id' => $costIds], during: $tenure->period);
            InvocationInput::redact($context, CorrectCost::class, ['jobId' => $tenure->jobIds, 'costId' => $costIds], during: $tenure->period);
        }
    }

    /**
     * Popis nákladů z `$costIds`, které jsou u přepsaných zakázek `$jobIds` dál, když ho naposled někdo napsal v `$period`.
     *
     * @param  list<string>  $jobIds
     * @param  list<string>  $costIds
     */
    private function forgetDescribed(array $jobIds, array $costIds, InvocationPeriod $period): void
    {
        /** @var list<string> $described */
        $described = DB::table('costs')->whereIn('job_id', $jobIds)->whereIn('id', $costIds)->whereNotNull('description')
            ->orderBy('id')->lockForUpdate()->pluck('id')->all();
        $written = array_map(fn (StoredEvent $recorded): string => $recorded->id, $this->events->latestOf(CostRecorded::class, $described));
        foreach ($described as $costId) {
            foreach ($this->events->matching(CostCorrected::class, aggregateId: $costId) as $correction) {
                if (in_array('description', (array) $correction->payload['fields'], true)) {
                    $written[$costId] = $correction->id;
                }
            }
        }
        $theirs = array_keys(array_filter($written, $period->covers(...)));
        DB::table('costs')->whereIn('id', $theirs)->update(['description' => null, 'updated_at' => now(), 'version' => DB::raw('version + 1')]);
    }

    /**
     * Přesuny nákladů k zakázce i od ní, od nejstaršího.
     *
     * @return list<StoredEvent>
     */
    private function moves(string $jobId): array
    {
        $moves = [];
        foreach (['previous_job_id', 'job_id'] as $side) {
            foreach ($this->events->matching(CostCorrected::class, [$side => $jobId]) as $event) {
                if ($event->payload['previous_job_id'] !== $event->payload['job_id']) {
                    $moves[$event->seq] = $event;
                }
            }
        }
        ksort($moves);

        return array_values($moves);
    }

    /**
     * Náklady, které od zakázky odešly, dokud patřila vymazávanému.
     *
     * @param  list<StoredEvent>  $moves
     * @return list<string>
     */
    private static function movedAway(array $moves, string $jobId, InvocationPeriod $period): array
    {
        $away = array_filter($moves, fn (StoredEvent $move): bool => $move->payload['previous_job_id'] === $jobId && $period->covers($move->id));

        return array_values(array_map(fn (StoredEvent $move): string => $move->aggregateId, $away));
    }

    /**
     * Náklady, které u zakázky byly na konci období: dnešní bez přesunů, které přišly až po něm. Náklad, který k zakázce
     * přešel až u jejího nového zákazníka, vymazanému nepatřil.
     *
     * @param  list<StoredEvent>  $moves
     * @return list<string>
     */
    private static function costsAtEnd(array $moves, string $jobId, InvocationPeriod $period): array
    {
        /** @var list<string> $today */
        $today = DB::table('costs')->where('job_id', $jobId)->orderBy('id')->pluck('id')->all();
        $there = array_fill_keys($today, true);
        foreach (array_reverse($moves) as $move) {
            if ($period->endedBefore($move->id)) {
                $there[$move->aggregateId] = $move->payload['previous_job_id'] === $jobId;
            }
        }

        return array_keys(array_filter($there));
    }
}

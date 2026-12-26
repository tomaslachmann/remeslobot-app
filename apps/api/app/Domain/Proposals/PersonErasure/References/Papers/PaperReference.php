<?php

namespace App\Domain\Proposals\PersonErasure\References\Papers;

use App\Domain\Actions\InvocationPeriod;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\PersonErasure\JobTenure;
use App\Domain\Papers\Events\PaperCreated;
use App\Domain\Papers\Events\PaperEdited;
use App\Domain\Papers\PersonErasure\PapersErasureStep;
use App\Domain\Proposals\PersonErasure\References\OutlivesTenure;
use Carbon\CarbonImmutable;

/**
 * Dokumenty člověka (jeho zakázek i psané přímo jemu). Nepodepsané maže krok dokumentů dřív, než je tu kdo hledá
 * ({@see PapersErasureStep}), proto je říká log událostí a ne tabulka.
 *
 * Verze dokumentu nese snímek zákazníka, pro kterého se psala. Po převodu zakázky je dokument o původním zákazníkovi,
 * dokud ho řemeslník neupraví; od té úpravy je o novém ({@see self::outliving()}).
 */
final readonly class PaperReference implements OutlivesTenure
{
    public function __construct(private EventLog $events) {}

    public function name(): string
    {
        return 'paper';
    }

    public function idsOfPersons(array $personIds): array
    {
        $own = array_merge(...array_map(fn (string $personId): array => $this->events->matching(PaperCreated::class, ['person_id' => $personId]), $personIds));
        /** @var list<string> $jobIds */
        $jobIds = Job::query()->whereIn('customer_person_id', $personIds)->orderBy('id')->pluck('id')->all();

        return array_values(array_unique([...self::idsOf($own), ...$this->idsOfJobs($jobIds)]));
    }

    public function idsOfJobs(array $jobIds): array
    {
        return self::idsOf($this->ofJobs($jobIds));
    }

    public function outliving(JobTenure $tenure): array
    {
        if ($tenure->period->until === null) {
            return [];
        }
        /** @var array<string, list<StoredEvent>> $written zápisy obsahu dokumentu v pořadí logu */
        $written = [];
        foreach ($this->ofJobs($tenure->jobIds) as $event) {
            if ($event->is(PaperCreated::class) || $event->is(PaperEdited::class)) {
                $written[$event->aggregateId][] = $event;
            }
        }
        $periods = [];
        foreach ($written as $paperId => $writes) {
            if (array_any($writes, fn (StoredEvent $write): bool => $tenure->period->covers($write->id))) {
                $rewritten = array_find($writes, fn (StoredEvent $write): bool => $tenure->period->endedBefore($write->id));
                $periods[] = [[$paperId], new InvocationPeriod($tenure->period->until, $rewritten?->id)];
            }
        }

        return $periods;
    }

    /**
     * @param  list<string>  $jobIds
     * @return list<StoredEvent>
     */
    private function ofJobs(array $jobIds): array
    {
        return $this->events->ofJobs((new PaperCreated)->aggregate(), $jobIds, CarbonImmutable::createFromTimestamp(0), PHP_INT_MAX);
    }

    /**
     * @param  list<StoredEvent>  $events
     * @return list<string>
     */
    private static function idsOf(array $events): array
    {
        return array_values(array_unique(array_map(fn (StoredEvent $event): string => $event->aggregateId, $events)));
    }
}

<?php

namespace App\Domain\Proposals\PersonErasure\References\Quotes;

use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\Proposals\PersonErasure\References\ReferencesOfJobs;
use App\Domain\Quotes\Events\QuoteCreated;
use App\Domain\Quotes\Events\QuoteDraftDeleted;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use Carbon\CarbonImmutable;

/**
 * Nabídky zakázek člověka a jejich revize: karty poslání, stažení a slevy nabídky nesou `quote_id`.
 *
 * Nepřijaté nabídky maže krok nabídek dřív, než krok návrhů karty hledá (#1569), a koncept smaže i řemeslník. Smazanou
 * nabídku proto řekne log událostí ({@see self::vanished()}).
 *
 * U zakázky, která přešla na jiného zákazníka, vezme koncept smazaný výmazem s sebou všechny své karty, i z doby
 * předchozího a dalšího zákazníka: stačí, že v době vymazaného vznikl nebo se upravil (každá událost nabídky).
 * Koncept, který zůstal nebo který smazal řemeslník ({@see QuoteDraftDeleted}), ne: jeho karty najde jen
 * {@see self::idsOfJobs()} a krok návrhů z nich vezme ty z doby vymazaného (#1570).
 */
final readonly class QuoteReference implements ReferencesOfJobs
{
    public function __construct(private JobTenures $tenures, private EventLog $events) {}

    public function name(): string
    {
        return 'quote';
    }

    public function idsOfPersons(array $personIds): array
    {
        $former = $this->tenures->ofPersons($personIds);
        $current = array_shift($former);
        $erased = [];
        foreach ($former as $tenure) {
            foreach ($this->vanished($tenure->jobIds) as $event) {
                if ($tenure->period->covers($event->id)) {
                    $erased[$event->aggregateId][] = $event;
                }
            }
        }
        $erased = array_diff_key($erased, $this->events->latestOf(QuoteDraftDeleted::class, array_keys($erased)));

        return array_values(array_unique([...$this->idsOfJobs($current->jobIds), ...self::idsOf(array_merge(...array_values($erased)))]));
    }

    public function idsOfJobs(array $jobIds): array
    {
        /** @var list<string> $quotes */
        $quotes = Quote::query()->whereIn('job_id', $jobIds)->orderBy('id')->pluck('id')->all();
        /** @var list<string> $revisions */
        $revisions = QuoteRevision::query()->whereIn('quote_id', $quotes)->orderBy('id')->pluck('id')->all();

        return [...$quotes, ...$revisions, ...self::idsOf($this->vanished($jobIds))];
    }

    /**
     * Události nabídek zakázek `$jobIds`, které už neexistují.
     *
     * @param  list<string>  $jobIds
     * @return list<StoredEvent>
     */
    private function vanished(array $jobIds): array
    {
        $events = $this->events->ofJobs((new QuoteCreated)->aggregate(), $jobIds, CarbonImmutable::createFromTimestamp(0), PHP_INT_MAX);
        $existing = Quote::query()->whereKey(array_values(array_unique(array_map(fn (StoredEvent $event): string => $event->aggregateId, $events))))->pluck('id')->all();

        return array_values(array_filter($events, fn (StoredEvent $event): bool => ! in_array($event->aggregateId, $existing, true)));
    }

    /**
     * ID nabídek a jejich verzí z událostí.
     *
     * @param  list<StoredEvent>  $events
     * @return list<string>
     */
    private static function idsOf(array $events): array
    {
        $ids = array_merge(...array_map(fn (StoredEvent $event): array => [$event->aggregateId, $event->payload['revision_id'] ?? null], $events));

        return array_values(array_unique(array_filter($ids, is_string(...))));
    }
}

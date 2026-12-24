<?php

namespace App\Domain\Proposals\PersonErasure\References\Quotes;

use App\Domain\Events\EventLog;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\Proposals\PersonErasure\References\ReferencesOfJobs;
use App\Domain\Quotes\Events\QuoteCreated;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use Carbon\CarbonImmutable;

/**
 * Nabídky zakázek člověka a jejich revize: karty poslání, stažení a slevy nabídky nesou `quote_id`.
 *
 * Nepřijaté nabídky maže krok nabídek dřív, než krok návrhů karty hledá (#1569). Smazanou nabídku proto řekne log
 * událostí: nabídka zakázky z doby, kdy patřila člověku ({@see JobTenures}), která už neexistuje. Koncept, který přešel
 * se zakázkou na jiného zákazníka a zůstal, mezi nimi není: jeho karty najde {@see self::idsOfJobs()} a krok návrhů
 * z nich vezme jen ty z doby vymazaného (#1570).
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
        $tenures = $this->tenures->ofPersons($personIds);
        $deleted = [];
        foreach ($tenures as $tenure) {
            foreach ($this->events->ofJobs((new QuoteCreated)->aggregate(), $tenure->jobIds, CarbonImmutable::createFromTimestamp(0), PHP_INT_MAX) as $event) {
                if ($tenure->period->covers($event->id)) {
                    $deleted[$event->aggregateId][] = $event->payload['revision_id'] ?? null;
                }
            }
        }
        foreach (Quote::query()->whereKey(array_keys($deleted))->get(['id']) as $kept) {
            unset($deleted[$kept->id]);
        }

        /** @var list<string> */
        return array_values(array_unique(array_filter([...$this->idsOfJobs($tenures[0]->jobIds), ...array_keys($deleted), ...array_merge(...array_values($deleted))], is_string(...))));
    }

    public function idsOfJobs(array $jobIds): array
    {
        $quotes = Quote::query()->whereIn('job_id', $jobIds)->orderBy('id')->pluck('id')->all();
        $revisions = QuoteRevision::query()->whereIn('quote_id', $quotes)->orderBy('id')->pluck('id')->all();

        /** @var list<string> */
        return [...$quotes, ...$revisions];
    }
}

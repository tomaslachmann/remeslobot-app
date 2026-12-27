<?php

namespace App\Domain\Documents\PersonErasure;

use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentDraftCreated;
use App\Domain\Documents\Events\DocumentDraftRevised;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\PersonErasure\JobTenure;
use App\Domain\Jobs\PersonErasure\JobTenures;
use Carbon\CarbonImmutable;

/**
 * Koncepty dokladů psané pro vymazávaného (#1570), i dávno smazané: jediná definice pro krok výmazu, který je maže, i pro
 * hledání jejich karet. Koncept se zakázkou přejít na jiného zákazníka může, proto patří tomu, pro koho se naposled psal,
 * jako koncept nabídky: každá úprava přepíše všechny položky a její událost (bez úprav založení) nese tehdejší zakázku nebo
 * člověka. Obsah kód nečte.
 */
final readonly class DraftsOfPersons
{
    public function __construct(private EventLog $events, private JobTenures $tenures) {}

    /**
     * ID dokladů, jejichž koncept se naposled psal pro někoho z `$personIds`; doklad mohl být mezitím vystavený ({@see Document}
     * řekne stav) nebo smazaný.
     *
     * @param  non-empty-list<string>  $personIds  člověk a všichni, kteří se do něj sloučili
     * @return list<string>
     */
    public function ids(array $personIds): array
    {
        $tenures = $this->tenures->strictlyOfPersons($personIds);
        $jobIds = array_merge(...array_map(fn (JobTenure $tenure): array => $tenure->jobIds, $tenures));
        $events = $this->events->ofJobs((new DocumentDraftCreated)->aggregate(), array_values(array_unique($jobIds)), CarbonImmutable::createFromTimestamp(0), PHP_INT_MAX);
        foreach ($personIds as $personId) {
            array_push($events, ...$this->events->matching(DocumentDraftCreated::class, ['person_id' => $personId]));
        }
        $documentIds = array_values(array_unique(array_map(fn (StoredEvent $event): string => $event->aggregateId, $events)));
        $written = [...$this->events->latestOf(DocumentDraftCreated::class, $documentIds), ...$this->events->latestOf(DocumentDraftRevised::class, $documentIds)];

        return array_keys(array_filter($written, fn (StoredEvent $write): bool => in_array($write->payload['person_id'], $personIds, true)
            || array_any($tenures, fn (JobTenure $tenure): bool => in_array($write->payload['job_id'], $tenure->jobIds, true) && $tenure->period->covers($write->id))));
    }
}

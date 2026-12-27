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
 * Koncepty dokladů vymazávaného (#1570), i dávno smazané: jediná definice pro krok výmazu, který je maže, i pro hledání
 * jejich karet. Jako u nepodepsaného předávacího protokolu jsou jeho všechny koncepty jeho současných zakázek, i psané pro
 * předchozího zákazníka: převod zakázky opravuje omyl při zakládání, takže text může být o něm, a po výmazu by koncept
 * nešel upravit ani vystavit. U zakázky, která od něj odešla, jen ty, které se naposled psaly, dokud byla jeho: každá úprava
 * přepíše všechny položky a její událost (bez úprav založení) nese tehdejší zakázku nebo člověka. Obsah kód nečte.
 */
final readonly class DraftsOfPersons
{
    public function __construct(private EventLog $events, private JobTenures $tenures) {}

    /**
     * ID dokladů, jejichž koncept patří někomu z `$personIds`; doklad mohl být mezitím vystavený ({@see Document}
     * řekne stav) nebo smazaný.
     *
     * @param  non-empty-list<string>  $personIds  člověk a všichni, kteří se do něj sloučili
     * @return list<string>
     */
    public function ids(array $personIds): array
    {
        $tenures = $this->tenures->ofPersons($personIds);
        // Koncept psaný přímo na jiného člověka a přiřazený k zakázce, která pak přešla k vymazávanému, události nenajdou.
        /** @var list<string> $current */
        $current = Document::query()->whereIn('job_id', $tenures[0]->jobIds)->orderBy('id')->pluck('id')->all();
        $jobIds = array_merge(...array_map(fn (JobTenure $tenure): array => $tenure->jobIds, $tenures));
        $events = $this->events->ofJobs((new DocumentDraftCreated)->aggregate(), array_values(array_unique($jobIds)), CarbonImmutable::createFromTimestamp(0), PHP_INT_MAX);
        foreach ($personIds as $personId) {
            array_push($events, ...$this->events->matching(DocumentDraftCreated::class, ['person_id' => $personId]));
        }
        $documentIds = array_values(array_unique(array_map(fn (StoredEvent $event): string => $event->aggregateId, $events)));
        $written = [...$this->events->latestOf(DocumentDraftCreated::class, $documentIds), ...$this->events->latestOf(DocumentDraftRevised::class, $documentIds)];

        $theirs = array_filter($written, fn (StoredEvent $write): bool => in_array($write->payload['person_id'], $personIds, true)
            || (is_string($write->payload['job_id']) && JobTenures::covers($tenures, $write->payload['job_id'], $write->id)));

        return array_values(array_unique([...$current, ...array_keys($theirs)]));
    }
}

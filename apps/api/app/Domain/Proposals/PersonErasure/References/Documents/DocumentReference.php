<?php

namespace App\Domain\Proposals\PersonErasure\References\Documents;

use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentDraftCreated;
use App\Domain\Documents\PersonErasure\DraftsOfPersons;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\PersonErasure\References\ReferencesOfJobs;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Doklady člověka (jeho zakázek i vystavené přímo jemu) a platby k nim: karty platby, dobropisu a znovuposlání dokladu
 * nesou `document_id`, storno platby `payment_id`. Vystavené doklady výmaz nemění (účetní doklad zůstává, ADR 0040).
 *
 * Nevystavený koncept maže krok dokladů dřív, než krok návrhů karty hledá, a smaže ho i řemeslník; smazaný proto řekne log
 * událostí. Smazaný koncept psaný pro vymazaného ({@see DraftsOfPersons}) vezme s sebou všechny své karty, i z doby, kdy
 * zakázka patřila jinému zákazníkovi. Koncept, který zůstal, ne: jeho karty najde jen {@see self::idsOfJobs()} a krok
 * návrhů z nich vezme ty z doby vymazaného (#1570).
 */
final readonly class DocumentReference implements ReferencesOfJobs
{
    public function __construct(private DraftsOfPersons $drafts, private EventLog $events) {}

    public function name(): string
    {
        return 'document';
    }

    public function idsOfPersons(array $personIds): array
    {
        /** @var list<string> $jobIds */
        $jobIds = Job::query()->whereIn('customer_person_id', $personIds)->orderBy('id')->pluck('id')->all();
        /** @var list<string> $direct */
        $direct = Document::query()->whereIn('person_id', $personIds)->orderBy('id')->pluck('id')->all();

        return array_values(array_unique([...$this->idsOfJobs($jobIds), ...self::withPayments($direct), ...self::vanished($this->drafts->ids($personIds))]));
    }

    public function idsOfJobs(array $jobIds): array
    {
        /** @var list<string> $documents */
        $documents = Document::query()->whereIn('job_id', $jobIds)->orderBy('id')->pluck('id')->all();
        $events = $this->events->ofJobs((new DocumentDraftCreated)->aggregate(), $jobIds, CarbonImmutable::createFromTimestamp(0), PHP_INT_MAX);

        return [...self::withPayments($documents), ...self::vanished(array_map(fn (StoredEvent $event): string => $event->aggregateId, $events))];
    }

    /**
     * @param  list<string>  $documentIds
     * @return list<string>
     */
    private static function withPayments(array $documentIds): array
    {
        /** @var list<string> $payments */
        $payments = DB::table('payment_allocations')->whereIn('document_id', $documentIds)->orderBy('payment_id')->distinct()->pluck('payment_id')->all();

        return [...$documentIds, ...$payments];
    }

    /**
     * Ty z dokladů `$documentIds`, které už neexistují.
     *
     * @param  list<string>  $documentIds
     * @return list<string>
     */
    private static function vanished(array $documentIds): array
    {
        /** @var list<string> $existing */
        $existing = Document::query()->whereKey($documentIds)->pluck('id')->all();

        return array_values(array_diff(array_unique($documentIds), $existing));
    }
}

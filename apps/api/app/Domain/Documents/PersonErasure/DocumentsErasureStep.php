<?php

namespace App\Domain\Documents\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentAssignedToJob;
use App\Domain\Documents\Events\DocumentDraftCreated;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventType;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;

/**
 * Krok výmazu člověka pro doklady (#296, #297, ADR 0040): doklady samy zůstávají beze změny, zmizí jen osobní údaje ze vstupů
 * příkazů. Důvod opravy ze vstupů, které dobropisy vystavily nebo zkusily vystavit ({@see CorrectionReasons}): zakázka
 * s vystaveným dokladem na jiného zákazníka nepřejde, takže dobropisy patří současnému.
 *
 * Položky konceptu ({@see ReviseInvoiceDraft}) a odběratel z karty ({@see IssueDocument}, #1570) zmizí i u konceptu, který
 * mezitím někdo smazal (zná ho už jen log událostí), a u zakázky, která s konceptem přešla na jiného zákazníka, ze vstupů
 * z doby, kdy byla vymazaného ({@see JobTenures}). Co je na vystaveném dokladu, drží jeho položky, snímek a pečeť.
 *
 * TODO(#1570): nevystavený koncept faktury vymazaného zůstává i s názvy položek (`document_lines`) a jde dál upravovat, takže
 * i pozdější vstup `ReviseInvoiceDraft` text nechá. Jestli má výmaz koncept smazat jako nepřijatou nabídku, čeká na rozhodnutí.
 */
final readonly class DocumentsErasureStep implements ErasureStep
{
    public function __construct(private EventLog $events, private JobTenures $tenures) {}

    public function name(): string
    {
        return 'documents';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        foreach ($personIds as $personId) {
            /** @var list<string> $documents */
            $documents = CustomerDocuments::of(Document::query(), $personId)->orderBy('id')->pluck('id')->all();
            CorrectionReasons::redact($context, $documents);
        }
        foreach ($this->tenures->ofPersons($personIds) as $tenure) {
            $documents = [...$this->documentsIn(DocumentDraftCreated::class, 'job_id', $tenure->jobIds), ...$this->documentsIn(DocumentAssignedToJob::class, 'job_id', $tenure->jobIds)];
            self::redactDrafts($context, $documents, $tenure->period);
        }
        // Koncept na člověka bez zakázky je jeho do přiřazení k zakázce; dál rozhoduje, čí je zakázka.
        $direct = $this->documentsIn(DocumentDraftCreated::class, 'person_id', $personIds);
        $assigned = $this->events->latestOf(DocumentAssignedToJob::class, $direct);
        self::redactDrafts($context, array_values(array_diff($direct, array_keys($assigned))), new InvocationPeriod);
        foreach ($assigned as $documentId => $event) {
            self::redactDrafts($context, [$documentId], new InvocationPeriod(until: $event->id));
        }
    }

    /** @param  list<string>  $documentIds */
    private static function redactDrafts(ActionContext $context, array $documentIds, InvocationPeriod $during): void
    {
        InvocationInput::redact($context, ReviseInvoiceDraft::class, ['documentId' => $documentIds], during: $during);
        InvocationInput::redact($context, IssueDocument::class, ['documentId' => $documentIds], during: $during);
    }

    /**
     * Doklady, jejichž událost `$type` nese v poli `$owner` některé z `$ids`, i dávno smazané.
     *
     * @param  class-string<EventType>  $type
     * @param  'job_id'|'person_id'  $owner
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function documentsIn(string $type, string $owner, array $ids): array
    {
        $documentIds = [];
        foreach ($ids as $id) {
            foreach ($this->events->matching($type, [$owner => $id]) as $event) {
                $documentIds[] = $event->aggregateId;
            }
        }

        return $documentIds;
    }
}

<?php

namespace App\Domain\Documents\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Actions\DeleteDocumentDraft;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentAssignedToJob;
use App\Domain\Documents\Events\DocumentDraftCreated;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventType;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;

/**
 * Krok výmazu člověka pro doklady (#296, #297, ADR 0040): vystavené doklady zůstávají beze změny, zmizí jen osobní údaje ze
 * vstupů příkazů.
 *
 * Nevystavený koncept, faktury i dobropisu, se smaže i s položkami stejně jako na pokyn řemeslníka ({@see DeleteDocumentDraft};
 * zakladatel 27. 12. 2026: „Ano, smazat (Recommended)“). U zakázky, která mezi zákazníky přešla, rozhoduje, pro koho se
 * naposled psal ({@see DraftsOfPersons}), stejně jako u konceptu nabídky. Souběžné vystavení drží řádek konceptu: buď
 * doběhne a doklad zůstane, nebo počká a koncept už nenajde. Založení a úprava čekají na zákazníka nebo zakázku a pak se
 * odmítnou ({@see ReviseInvoiceDraft}).
 *
 * Důvod opravy ze vstupů, které dobropisy vystavily nebo zkusily vystavit ({@see CorrectionReasons}): zakázka
 * s vystaveným dokladem na jiného zákazníka nepřejde, takže dobropisy patří současnému.
 *
 * Položky konceptu ({@see ReviseInvoiceDraft}) a odběratel z karty ({@see IssueDocument}, #1570) zmizí i u konceptu, který
 * mezitím někdo smazal (zná ho už jen log událostí), a u zakázky, která s konceptem přešla na jiného zákazníka, ze vstupů
 * z doby, kdy byla vymazaného ({@see JobTenures}). Co je na vystaveném dokladu, drží jeho položky, snímek a pečeť.
 */
final readonly class DocumentsErasureStep implements ErasureStep
{
    public function __construct(private EventLog $events, private JobTenures $tenures, private DraftsOfPersons $drafts) {}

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
        // Až po důvodech oprav: ty se hledají podle dokladů, které ještě existují.
        $this->deleteDrafts($context, $personIds);
    }

    /**
     * @param  non-empty-list<string>  $personIds
     *
     * @throws Rejection
     */
    private function deleteDrafts(ActionContext $context, array $personIds): void
    {
        // Zakázky se zamykají před koncepty, jako u úpravy. Ty, které přešly na jiného zákazníka, zamkl předem krok zakázek.
        JobCustomer::lockJobsOf($personIds);
        $drafts = Document::query()->whereKey($this->drafts->ids($personIds))->where('state', Document::DRAFT)->orderBy('id')->lockForUpdate()->get();
        foreach ($drafts as $draft) {
            // Vnitřek akce, ne `Actions::run`: smazání je součást běžícího výmazu a jeho záznamu příkazu.
            (new DeleteDocumentDraft($draft->id, $draft->version))->handle($context);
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

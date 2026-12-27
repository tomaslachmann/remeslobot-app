<?php

namespace App\Domain\Documents\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Actions\DeleteDocumentDraft;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentAssignedToJob;
use App\Domain\Documents\Events\DocumentDraftCreated;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventType;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;

/**
 * Krok výmazu člověka pro doklady (#296, #297, ADR 0040): vystavené doklady zůstávají beze změny, zmizí jen osobní údaje ze
 * vstupů příkazů.
 *
 * Nevystavený koncept, faktury i dobropisu, se smaže i s položkami stejně jako na pokyn řemeslníka ({@see DeleteDocumentDraft};
 * zakladatel 27. 12. 2026: „Ano, smazat (Recommended)“). Které koncepty to jsou, říká {@see DraftsOfPersons}. Souběžné vystavení drží řádek konceptu: buď
 * doběhne a doklad zůstane, nebo počká a koncept už nenajde. Založení a úprava čekají na zákazníka nebo zakázku a pak se
 * odmítnou ({@see ReviseInvoiceDraft}).
 *
 * Důvod opravy zmizí ze vstupů, které dobropisy vystavily nebo zkusily vystavit ({@see CorrectionReasons}), i u konceptu,
 * který řemeslník dřív zahodil. Zakázka s vystaveným dokladem na jiného zákazníka nepřejde, období tu proto netřeba.
 *
 * Položky konceptu ({@see ReviseInvoiceDraft}), odběratel z karty a důvod odmítnutého vystavení, který položky jmenuje
 * ({@see IssueDocument}, #1570), zmizí i u konceptu, který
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
        $written = $this->drafts->ids($personIds);
        CorrectionReasons::redact($context, $written);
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
        self::deleteDrafts($context, $written);
        // Koncept vymazaného, který už neexistuje, nikomu dalšímu neslouží: jeho položky zmizí ze všech vstupů a důvodů, i z pokusu
        // o vystavení po přechodu zakázky na jiného zákazníka. Po smazání zbývají jen vystavené doklady a u těch rozhoduje období.
        /** @var list<string> $issued */
        $issued = Document::query()->whereKey($written)->pluck('id')->all();
        self::redactDrafts($context, array_values(array_diff($written, $issued)), new InvocationPeriod);
    }

    /**
     * Zakázky, současné i ty, které přešly na jiného zákazníka, už drží předchozí kroky: zakázka se zamyká před konceptem.
     *
     * @param  list<string>  $documentIds
     *
     * @throws Rejection
     */
    private static function deleteDrafts(ActionContext $context, array $documentIds): void
    {
        $drafts = Document::query()->whereKey($documentIds)->where('state', Document::DRAFT)->orderBy('id')->lockForUpdate()->get();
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

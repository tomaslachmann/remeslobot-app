<?php

namespace App\Domain\Documents\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\FromQuote\AcceptedQuoteLines;
use App\Domain\Documents\Events\DocumentAssignedToJob;
use App\Domain\Jobs\Job;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Doklad bez zakázky přiřadí k zakázce téhož zákazníka (#1882, story #1659; zakladatel 9. 12. 2026: „Ano, jen zařazení
 * (Doporučeno)“). Mění se jen zařazení: číslo, obsah, pečeť ani PDF vystaveného dokladu ne (výjimku v triggeru
 * `protect_document` má jen zařazení). Jde to jednou: doklad, který zakázku má, se nepřeřadí.
 *
 * Opravné doklady (dobropis) jdou se svým původním dokladem, aby zařazení faktury a dobropisu bylo stejné, jak ho žádá
 * `CreateDocumentDraft`: koncepty posunou verzi (karta nad starou verzí nic nevystaví), vystavené zůstanou ve své verzi.
 * Opravný doklad sám přiřadit nejde, jen s původním. Odkaz do portálu na člověka ukazuje vystavené doklady dál
 * ({@see PortalLink::keepAssigned()}, #1918).
 *
 * Bez dopadu ven, jako koncept dokladu: volná za uživatele, zákazník doklady nemění. Třídu rizika zvolila implementace
 * (#1882), zakladatel ji nerozhodl.
 *
 * Odmítnutí: `document_has_job`, `correction_follows_original`, `job_of_other_customer`.
 */
final readonly class AssignDocumentToJob implements Action, ConcernsCustomer, CustomerNever, FreeForUser
{
    public function __construct(public string $documentId, public string $jobId) {}

    public function customerId(): string
    {
        return DocumentCustomer::of(AggregateLookup::find(Document::class, $this->documentId));
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $document = LockedAggregate::find(Document::class, $this->documentId);
        $job = AggregateLookup::find(Job::class, $this->jobId);
        if ($document->job_id !== null) {
            throw new Rejection('document_has_job', 'Doklad už u zakázky je a přeřadit ho nejde.');
        }
        if ($document->original_document_id !== null) {
            throw new Rejection('correction_follows_original', 'Opravný doklad jde se svým původním dokladem; přiřaď k zakázce ten.');
        }
        $person = (string) $document->person_id;
        if (strtolower($job->customer_person_id) !== strtolower($person)) {
            throw new Rejection('job_of_other_customer', 'Zakázka patří jinému zákazníkovi než doklad.');
        }

        // Zakázka s přijatou nabídkou se slevou fakturu zatím nedostane ani přiřazením (#2444).
        AcceptedQuoteLines::assertInvoiceable($job->id);

        // Vystavené doklady, které odkaz na člověka už ukazoval, na něm zůstanou (#1918).
        /** @var list<string> $issued */
        $issued = self::family($document)->where('state', Document::ISSUED)->pluck('id')->all();
        $assigned = ['job_id' => $job->id, 'person_id' => null, 'updated_at' => now()];
        $moved = self::family($document)->where('state', Document::DRAFT)->update([...$assigned, 'version' => DB::raw('version + 1')])
            + self::family($document)->where('state', Document::ISSUED)->update($assigned);
        PortalLink::keepAssigned($person, $issued);
        $document->refresh();
        $corrections = $moved - 1;

        $document->recorded($context, DocumentAssignedToJob::class, ['person_id' => $person, 'corrections' => $corrections]);

        return ['document_id' => $document->id, 'job_id' => $job->id, 'corrections' => $corrections];
    }

    /**
     * Doklad `$document` a jeho opravné doklady na témže člověku.
     *
     * @return Builder<Document>
     */
    private static function family(Document $document): Builder
    {
        return Document::query()->whereNull('job_id')->where('person_id', $document->person_id)
            ->where(fn (Builder $documents) => $documents->whereKey($document->id)->orWhere('original_document_id', $document->id));
    }
}

<?php

use App\Domain\Actions\Outcome;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\DeleteDocumentDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;

it('koncept faktury nemá číslo ani řadu a událost nese jen vazbu na zakázku a typ', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);
    $document = DocumentDrafts::load($company, $id);

    expect($document->state)->toBe(Document::DRAFT)
        ->and($document->doc_type)->toBe(InvoiceType::NAME)
        ->and($document->version)->toBe(1)
        ->and([$document->series_id, $document->number, $document->issued_at, $document->original_document_id])->toBe([null, null, null, null])
        // Koncept číslo nebere: řada vznikne až prvním vystavením.
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(0)
        ->and(CompanyActions::events($company, 'document.'))->toEqual([
            ['type' => 'document.draft_created', 'aggregate_id' => $id, 'payload' => ['job_id' => $document->job_id, 'doc_type' => InvoiceType::NAME]],
        ]);
});

it('smazání konceptu je povolené a v řadě nenechá díru', function () {
    $company = Companies::create('Hájek');
    $first = DocumentDrafts::create($company);
    expect(DocumentDrafts::issue($company, $first))->toBe(1);
    $draft = DocumentDrafts::create($company, job: DocumentDrafts::job($company, '777123457'));
    DocumentDrafts::addLine($company, $draft);
    DocumentDrafts::addLine($company, $draft, 2);

    $deleted = CompanyActions::run($company, new DeleteDocumentDraft($draft, 1));
    $next = DocumentDrafts::create($company, job: DocumentDrafts::job($company, '777123458'));

    expect($deleted->ok())->toBeTrue()
        ->and($deleted->data)->toMatchArray(['document_id' => $draft, 'version' => 1])
        ->and(fn () => DocumentDrafts::load($company, $draft))->toThrow(ModelNotFoundException::class)
        ->and(DocumentDrafts::count($company, 'document_lines'))->toBe(0)
        ->and(DocumentDrafts::issue($company, $next))->toBe(2)
        ->and(array_column(CompanyActions::events($company, 'document.draft_deleted'), 'aggregate_id'))->toBe([$draft]);
});

it('vystavený doklad smazat nejde: oprava je jen dobropisem', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);
    DocumentDrafts::issue($company, $id);

    $result = CompanyActions::run($company, new DeleteDocumentDraft($id, 1));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode('none'))->toBe('document_issued')
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::ISSUED)
        ->and(CompanyActions::events($company, 'document.draft_deleted'))->toBe([]);
});

it('zastaralé smazání skončí konfliktem a koncept zůstane', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);

    $result = CompanyActions::run($company, new DeleteDocumentDraft($id, 2));

    expect($result->outcome)->toBe(Outcome::Conflict)
        ->and(DocumentDrafts::load($company, $id)->state)->toBe(Document::DRAFT);
});

it('stejný klíč zopakuje smazání bez další události', function () {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);
    $key = (string) Str::uuid7();
    $first = CompanyActions::run($company, new DeleteDocumentDraft($id, 1), $key);
    $replay = CompanyActions::run($company, new DeleteDocumentDraft($id, 1), $key);

    expect($first->ok())->toBeTrue()
        ->and($replay->data)->toBe($first->data)
        ->and(count(CompanyActions::events($company, 'document.draft_deleted')))->toBe(1);
});

it('neznámý typ dokladu koncept nezaloží', function () {
    $company = Companies::create('Hájek');
    $result = CompanyActions::run($company, new CreateDocumentDraft(DocumentDrafts::job($company), 'proforma'));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode('none'))->toBe('unknown_document_type')
        ->and(DocumentDrafts::count($company))->toBe(0);
});

it('dobropis má vlastní řadu a odkazuje na vystavenou fakturu, kterou opravuje', function () {
    $company = Companies::create('Hájek');
    $job = DocumentDrafts::job($company);
    $invoice = DocumentDrafts::create($company, job: $job);
    DocumentDrafts::issue($company, $invoice);
    $creditNote = DocumentDrafts::create($company, CreditNoteType::NAME, $job, $invoice);

    expect(DocumentDrafts::load($company, $creditNote)->original_document_id)->toBe($invoice)
        ->and(DocumentDrafts::issue($company, $creditNote))->toBe(1)
        ->and(DocumentDrafts::issue($company, DocumentDrafts::create($company, job: $job)))->toBe(2)
        ->and(DocumentDrafts::count($company, 'number_series'))->toBe(2)
        ->and(DocumentDrafts::load($company, $creditNote)->series_id)->not->toBe(DocumentDrafts::load($company, $invoice)->series_id);
});

it('odkaz na opravovaný doklad musí sedět s typem, stavem i zakázkou', function (Closure $command, string $code) {
    $company = Companies::create('Hájek');
    $job = DocumentDrafts::job($company);
    $issued = DocumentDrafts::create($company, job: $job);
    DocumentDrafts::issue($company, $issued);
    $creditNote = DocumentDrafts::create($company, CreditNoteType::NAME, $job, $issued);
    DocumentDrafts::issue($company, $creditNote);
    $documents = [
        'issued' => $issued,
        'draft' => DocumentDrafts::create($company, job: $job),
        'credit_note' => $creditNote,
        'other_job' => DocumentDrafts::job($company, '777123457'),
    ];
    $before = DocumentDrafts::count($company);

    $result = CompanyActions::run($company, $command($job, $documents));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode('none'))->toBe($code)
        ->and(DocumentDrafts::count($company))->toBe($before);
})->with([
    'dobropis bez opravované faktury' => [fn ($job) => new CreateDocumentDraft($job, CreditNoteType::NAME), 'original_required'],
    'faktura s odkazem' => [fn ($job, $documents) => new CreateDocumentDraft($job, InvoiceType::NAME, $documents['issued']), 'original_not_allowed'],
    'dobropis ke konceptu faktury' => [fn ($job, $documents) => new CreateDocumentDraft($job, CreditNoteType::NAME, $documents['draft']), 'invalid_original'],
    'dobropis k dobropisu' => [fn ($job, $documents) => new CreateDocumentDraft($job, CreditNoteType::NAME, $documents['credit_note']), 'invalid_original'],
    'dobropis u jiné zakázky' => [fn ($job, $documents) => new CreateDocumentDraft($documents['other_job'], CreditNoteType::NAME, $documents['issued']), 'invalid_original'],
]);

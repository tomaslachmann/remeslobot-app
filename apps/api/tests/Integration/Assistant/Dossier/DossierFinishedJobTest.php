<?php

use App\Domain\Assistant\Context\Dossier\OpenItems\Jobs\FinishedJobItems;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubjects;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\JobStatus;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Jobs;
use Tests\Support\Quotes;

/*
 * Dokončená zakázka ve složce zakázky (#1576, story #55, UC-6): jen fakta, žádné pravidlo „24 hodin“.
 *
 * | Situace | Ve složce (`open_items.finished_job`) |
 * |---|---|
 * | dokončená, přijatá nabídka, bez dokladu | dokončeno kdy, přijatá nabídka (verze, částka), `without_document: true` |
 * | dokončená s vystavenou fakturou | totéž s doklady a `without_document: false` |
 * | dokončená bez nabídky a bez dokladu | dokončeno kdy, `without_document: true`, nabídky chybí |
 * | nabídka odeslaná, ale nepřijatá | mezi přijatými chybí |
 * | otevřená zakázka | nic |
 * | jen koncept faktury | `without_document: true`, bez dokladů |
 * | faktura s dobropisem | oba jsou doklady zakázky, `without_document: false` |
 * | doklad na zákazníka bez zakázky | `without_document` zůstává, doklad je v `customer_documents_without_job` |
 * | dvě přijaté nabídky; limit | obě přijaté; nejvýš `$limit` |
 * | složka člověka a firmy | nic (dokončená zakázka v nich není) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    test()->travelTo(Appointments::at('2026-11-05 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    $this->job = DocumentDrafts::job($this->company);
});

/** Zakázka dokončená s nabídkou ve stavu `$state` (`null` = bez nabídky); vrátí ID nabídky. */
function dossierFinishedJob(mixed $company, string $job, ?string $state): ?string
{
    $quote = null;
    if ($state !== null) {
        $quote = CompanyActions::run($company, new CreateQuote($job, Quotes::content()))->data['quote_id'];
        expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
        if ($state === Quote::ACCEPTED) {
            Quotes::setState($company, $quote, Quote::ACCEPTED);
        }
    }
    $version = Jobs::load($company, $job)->version;
    expect(Jobs::run($company, new OverrideJobStatus($job, JobStatus::Completed, $version))->ok())->toBeTrue();

    return $quote;
}

/**
 * Část `finished_job` ve složce zakázky.
 *
 * @return list<array<string, mixed>>|null
 */
function dossierFinished(mixed $company, string $job): ?array
{
    return Dossiers::of($company, CueSubject::JOB, $job, Appointments::at('2026-11-06 09:00'))['open_items'][FinishedJobItems::NAME] ?? null;
}

it('dokončená zakázka s přijatou nabídkou bez dokladu nese dokončeno kdy, nabídku s verzí a částkou a without_document', function () {
    $quote = dossierFinishedJob($this->company, $this->job, Quote::ACCEPTED);

    $at = dossierFinished($this->company, $this->job)[0]['completed_at'] ?? null;

    expect($at)->toBeString()
        ->and(dossierFinished($this->company, $this->job))->toBe([[
            'job_id' => $this->job,
            'completed_at' => $at,
            'accepted_quotes' => [['quote_id' => $quote, 'revision_no' => 1, 'currency' => 'CZK', 'payable_hellers' => 700000]],
            'without_document' => true,
        ]]);
});

it('dokončená zakázka s vystavenou fakturou nese doklady a without_document false', function () {
    dossierFinishedJob($this->company, $this->job, Quote::ACCEPTED);
    $invoice = DocumentDrafts::create($this->company, job: $this->job);
    expect(CompanyActions::run($this->company, new IssueDocumentContent($invoice, lumpSum: 700000))->ok())->toBeTrue();

    $item = dossierFinished($this->company, $this->job)[0] ?? [];

    expect($item['without_document'])->toBeFalse()
        ->and($item['documents'])->toHaveCount(1)
        ->and($item['documents'][0])->toMatchArray(['id' => $invoice, 'doc_type' => 'invoice', 'number' => '2026000001']);
});

it('dokončená zakázka bez nabídky a bez dokladu: jen dokončeno kdy a without_document', function () {
    dossierFinishedJob($this->company, $this->job, null);

    $at = dossierFinished($this->company, $this->job)[0]['completed_at'] ?? null;

    expect($at)->toBeString()
        ->and(dossierFinished($this->company, $this->job))->toBe([[
            'job_id' => $this->job,
            'completed_at' => $at,
            'without_document' => true,
        ]]);
});

it('odeslaná, ale nepřijatá nabídka mezi přijatými není', function () {
    dossierFinishedJob($this->company, $this->job, Quote::SENT);

    expect(dossierFinished($this->company, $this->job)[0] ?? [])->not->toHaveKey('accepted_quotes');
});

it('otevřená zakázka ve složce nic nemá a složka firmy dokončenou zakázku nenese', function () {
    expect(dossierFinished($this->company, $this->job))->toBeNull();

    dossierFinishedJob($this->company, $this->job, Quote::ACCEPTED);

    expect(dossierFinished($this->company, $this->job))->not->toBeNull()
        ->and(Dossiers::of($this->company, CueSubject::COMPANY, $this->company->id)['open_items'][FinishedJobItems::NAME] ?? null)->toBeNull();
});

it('jen koncept faktury není doklad zakázky', function () {
    dossierFinishedJob($this->company, $this->job, Quote::ACCEPTED);
    DocumentDrafts::create($this->company, job: $this->job);

    $item = dossierFinished($this->company, $this->job)[0] ?? [];

    expect($item['without_document'])->toBeTrue()->and($item)->not->toHaveKey('documents');
});

it('faktura s dobropisem: oba jsou doklady zakázky', function () {
    dossierFinishedJob($this->company, $this->job, Quote::ACCEPTED);
    $invoice = DocumentDrafts::create($this->company, job: $this->job);
    expect(CompanyActions::run($this->company, new IssueDocumentContent($invoice, lumpSum: 1240000))->ok())->toBeTrue()
        ->and(CreditNotes::issue($this->company, $invoice, [CreditNotes::amount(1, 1240000)], -1240000)->ok())->toBeTrue();

    $item = dossierFinished($this->company, $this->job)[0] ?? [];

    expect($item['without_document'])->toBeFalse()
        ->and(array_column($item['documents'], 'doc_type'))->toBe(['invoice', 'credit_note']);
});

it('doklad na zákazníka bez zakázky `without_document` nemění, ale je vedle něj', function () {
    dossierFinishedJob($this->company, $this->job, Quote::ACCEPTED);
    $invoice = DocumentDrafts::create($this->company, job: $this->job);
    expect(CompanyActions::run($this->company, new IssueDocumentContent($invoice, lumpSum: 700000))->ok())->toBeTrue();
    PersonDocuments::move($this->company, $invoice, Jobs::load($this->company, $this->job)->customer_person_id);

    $item = dossierFinished($this->company, $this->job)[0] ?? [];

    expect($item['without_document'])->toBeTrue()
        ->and($item)->not->toHaveKey('documents')
        ->and(array_column($item['customer_documents_without_job'], 'id'))->toBe([$invoice]);
});

it('dvě přijaté nabídky jsou obě ve složce a limit omezuje nabídky i doklady', function () {
    dossierFinishedJob($this->company, $this->job, Quote::ACCEPTED);
    $second = CompanyActions::run($this->company, new CreateQuote($this->job, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($this->company, SendQuote::direct($second, 1))->ok())->toBeTrue();
    Quotes::setState($this->company, $second, Quote::ACCEPTED);
    foreach ([1, 2] as $_) {
        $invoice = DocumentDrafts::create($this->company, job: $this->job);
        expect(CompanyActions::run($this->company, new IssueDocumentContent($invoice, lumpSum: 100000))->ok())->toBeTrue();
    }

    $item = dossierFinished($this->company, $this->job)[0] ?? [];
    $limited = CompanyContext::run($this->company->id, fn () => app(FinishedJobItems::class)->of(app(DossierSubjects::class)->get(CueSubject::JOB)->focus($this->job), now()->toImmutable(), 1))[0] ?? [];

    expect($item['accepted_quotes'])->toHaveCount(2)->and($item['documents'])->toHaveCount(2)
        ->and($limited['accepted_quotes'])->toHaveCount(1)->and($limited['documents'])->toHaveCount(1);
});

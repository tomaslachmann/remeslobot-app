<?php

use App\Domain\Assistant\Context\Dossier\OpenItems\Jobs\FinishedJobItems;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\JobStatus;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Quote;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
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
        expect(Quotes::run($company, new SendQuote($quote, 1))->ok())->toBeTrue();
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

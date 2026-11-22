<?php

use App\Domain\Actions\Outcome;
use App\Domain\Documents\Document;
use App\Domain\Documents\Internal\NumberSeries;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;

uses(CleanDatabase::class);

/*
 * Mez řady (#48): rok a pořadí na 6 míst dají číslo dokladu a VS o 10 číslicích. K mezi se řada dostane jen
 * posunem pod vlastníkem databáze ({@see DocumentDrafts::moveInvoiceSeries()}); proto Integration. Souběh na mezi
 * je v `NumberSeriesConcurrencyTest`.
 */

it('poslední pořadí řady se vystaví, za mezí řada vystavení odmítne a nic nezapečetí', function () {
    $company = Companies::create('Hájek');
    DocumentDrafts::take($company);
    DocumentDrafts::moveInvoiceSeries($company, NumberSeries::MAX_NUMBER);

    $last = DocumentDrafts::issue($company, DocumentDrafts::create($company));
    $draft = DocumentDrafts::create($company);
    $over = CompanyActions::run($company, new IssueDocumentContent($draft));

    expect($last)->toBe(999999)
        ->and($over->outcome)->toBe(Outcome::Rejected)
        ->and($over->rejectionCode('none'))->toBe('number_series_exhausted')
        ->and(DocumentDrafts::load($company, $draft)->state)->toBe(Document::DRAFT)
        ->and(DocumentDrafts::load($company, $draft)->seal_no)->toBeNull()
        ->and(CompanyContext::run($company->id, fn () => [DB::table('documents')->whereNotNull('seal_no')->count(), DB::table('number_series')->value('next_no')]))
        ->toBe([2, NumberSeries::MAX_NUMBER + 1]);
});

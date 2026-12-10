<?php

use App\Domain\Actions\Actor;
use App\Domain\Documents\Customer\CustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\People\Actions\MergePersons;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\People;
use Tests\Support\Proposals;

uses(CleanDatabase::class);

it('doklady zákazníka jsou doklady jeho zakázek i doklady na něj bez zakázky; doklad jiného člověka tam není', function () {
    $company = Companies::create('Firma');
    $viaJob = DocumentDrafts::create($company, job: DocumentDrafts::job($company));
    $direct = DocumentDrafts::create($company, job: DocumentDrafts::job($company, '+420777100301'));
    $other = DocumentDrafts::create($company, job: DocumentDrafts::job($company, '+420777100302'));
    $customer = People::create($company, 'Petr Svoboda', '+420777100300');
    $stranger = People::create($company, 'Eva Cizí', '+420777100399');
    foreach ([$direct => $customer, $other => $stranger] as $id => $person) {
        expect(CompanyActions::run($company, new IssueDocumentContent($id, lumpSum: 100000))->ok())->toBeTrue();
        PersonDocuments::move($company, $id, $person);
    }
    $jobCustomer = CompanyContext::run($company->id, fn () => DB::table('jobs')->where('id', Document::query()->findOrFail($viaJob)->job_id)->value('customer_person_id'));

    $of = fn (string $person): array => CompanyContext::run($company->id, fn () => CustomerDocuments::of(Document::query(), $person)->pluck('id')->all());

    expect($of($customer))->toBe([$direct])
        ->and($of($stranger))->toBe([$other])
        ->and($of($jobCustomer))->toBe([$viaJob]);
});

it('po sloučení lidí zůstává vystavený doklad bez zakázky na sloučeném, výsledný člověk ho zatím nemá (TODO #1882)', function () {
    $company = Companies::create('Firma');
    $from = People::create($company, 'Petr Svoboda', '+420777100300');
    $into = People::create($company, 'Petr Svoboda st.', '+420777100301');
    $id = DocumentDrafts::create($company, job: DocumentDrafts::job($company));
    expect(CompanyActions::run($company, new IssueDocumentContent($id, lumpSum: 100000))->ok())->toBeTrue();
    PersonDocuments::move($company, $id, $from);

    $merged = CompanyActions::run($company, new MergePersons($from, $into), actor: Actor::tradesman($company->id, Proposals::tradesman($company)));
    $of = fn (string $person): array => CompanyContext::run($company->id, fn () => CustomerDocuments::of(Document::query(), $person)->pluck('id')->all());

    expect($merged->ok())->toBeTrue()
        ->and($of($into))->toBe([])
        ->and($of($from))->toBe([$id]);
});

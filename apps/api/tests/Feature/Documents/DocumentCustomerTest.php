<?php

use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Support\Companies;
use Tests\Support\Documents\DocumentDrafts;

it('zákazník dokladu je zákazník jeho zakázky a odběratel je týž člověk', function () {
    $company = Companies::create('Firma');
    $document = DocumentDrafts::load($company, DocumentDrafts::create($company));

    [$customer, $buyer, $jobCustomer] = CompanyContext::run($company->id, fn (): array => [
        DocumentCustomer::of($document),
        Parties::buyer($document)['person_id'],
        Job::query()->findOrFail($document->job_id)->customer_person_id,
    ]);

    expect($customer)->toBe($jobCustomer)->and($buyer)->toBe($jobCustomer);
});

it('zákazníka dokladu jiné firmy nenajde: 404', function () {
    [$a, $b] = Companies::two();
    $document = DocumentDrafts::load($a, DocumentDrafts::create($a));

    expect(fn () => CompanyContext::run($b->id, fn () => DocumentCustomer::of($document)))->toThrow(ModelNotFoundException::class);
});

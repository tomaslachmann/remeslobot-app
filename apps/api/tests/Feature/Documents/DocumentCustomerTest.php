<?php

use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Document;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\People;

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

it('zákazník dokladu bez zakázky je jeho člověk a odběratel je týž člověk', function () {
    $company = Companies::create('Firma');
    $id = DocumentDrafts::create($company);
    $person = People::create($company, 'Petr Svoboda', '777100300');
    CompanyActions::run($company, new RunStatement('update documents set job_id = null, person_id = ? where id = ?', [$person, $id]));
    $document = DocumentDrafts::load($company, $id);

    [$customer, $buyer] = CompanyContext::run($company->id, fn (): array => [DocumentCustomer::of($document), Parties::buyer($document)['person_id']]);

    expect($customer)->toBe($person)->and($buyer)->toBe($person);
});

it('člověka dokladu bez zakázky v jiné firmě nenajde: 404', function () {
    [$a, $b] = Companies::two();
    $id = DocumentDrafts::create($a);
    $person = People::create($a, 'Petr Svoboda', '777100301');
    CompanyActions::run($a, new RunStatement('update documents set job_id = null, person_id = ? where id = ?', [$person, $id]));
    $document = DocumentDrafts::load($a, $id);

    expect(fn () => CompanyContext::run($b->id, fn () => DocumentCustomer::of($document)))->toThrow(ModelNotFoundException::class);
});

it('zákazníci víc dokladů naráz: zakázka i člověk bez zakázky jako při jednom, ve dvou dotazech', function () {
    $company = Companies::create('Firma');
    $viaJob = DocumentDrafts::create($company);
    $direct = DocumentDrafts::create($company);
    $person = People::create($company, 'Petr Svoboda', '777100302');
    CompanyActions::run($company, new RunStatement('update documents set job_id = null, person_id = ? where id = ?', [$person, $direct]));
    $documents = [DocumentDrafts::load($company, $viaJob), DocumentDrafts::load($company, $direct)];

    $queries = [];
    [$batch, $single] = CompanyContext::run($company->id, function () use ($documents, &$queries): array {
        DB::listen(function ($query) use (&$queries) {
            if (str_contains($query->sql, ' from ')) {
                $queries[] = $query->sql;
            }
        });
        $batch = DocumentCustomer::ofMany($documents);
        $counted = count($queries);

        return [[$batch, $counted], array_map(fn (Document $document) => DocumentCustomer::of($document), $documents)];
    });

    expect($batch[1])->toBe(2)
        ->and(array_values($batch[0]))->toBe($single)
        ->and(array_keys($batch[0]))->toBe([$viaJob, $direct])
        ->and($batch[0][$direct])->toBe($person);
});

it('zákazníky dávky jiné firmy nenajde: 404', function () {
    [$a, $b] = Companies::two();
    $document = DocumentDrafts::load($a, DocumentDrafts::create($a));

    expect(fn () => CompanyContext::run($b->id, fn () => DocumentCustomer::ofMany([$document])))->toThrow(ModelNotFoundException::class);
});

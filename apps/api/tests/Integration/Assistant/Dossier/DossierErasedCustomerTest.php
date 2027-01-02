<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Context\Dossier\OpenItems\Documents\DocumentItems;
use App\Domain\People\Actions\ErasePerson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Rules;

/*
 * Nezaplacená faktura vymazaného zákazníka ve složce, ze které Bára myslí (#297): sama ji nepřipomíná, i když je po
 * splatnosti. Platí pro fakturu u zakázky i přímo na člověka; faktury ostatních zákazníků ve složce zůstávají.
 */
uses(CleanDatabase::class);

it('faktury vymazaného na poradě firmy ani ve složce zakázky nejsou, ostatní ano', function (bool $withoutJob) {
    test()->travelTo(Appointments::at('2026-11-05 10:00'));
    $company = Companies::create('Hájek podlahy');
    // Doklady po splatnosti má porada, jen když je jejich hlídání zapnuté (#2540).
    Rules::activity($company, true, 'overdue_invoices');
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    $job = DocumentDrafts::job($company);
    $customer = (string) CompanyContext::run($company->id, fn () => DB::table('jobs')->where('id', $job)->value('customer_person_id'));
    $invoice = DocumentDrafts::create($company, job: $job);
    GoldenDocuments::issue($company, $invoice, CreditNotes::INVOICE);
    if ($withoutJob) {
        PersonDocuments::move($company, $invoice, $customer);
    }
    $other = CreditNotes::invoice($company);
    $documents = fn (string $type, string $id): array => array_column(Dossiers::of($company, $type, $id, Appointments::at('2026-11-25 10:00'))['open_items'][DocumentItems::NAME] ?? [], 'document_id');

    expect($documents('company', $company->id))->toEqualCanonicalizing([$invoice, $other]);

    expect(CompanyActions::run($company, new ErasePerson($customer), actor: Actor::tradesman($company->id, $owner->id))->ok())->toBeTrue();

    expect($documents('company', $company->id))->toBe([$other])
        ->and($documents('job', $job))->toBe([]);
})->with(['u zakázky' => [false], 'přímo na člověka' => [true]]);

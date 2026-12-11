<?php

use App\Domain\Company\Company;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Jobs\JobCustomer;
use App\Support\Random\RandomToken;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsideAction;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\People;

uses(CleanDatabase::class);

/*
 * Doklady na stránce odkazu na člověka (#1881, tabulka chování: „zákazník otevře odkaz → vidí své faktury bez
 * zakázky“): stránka ukáže jen vystavené doklady bez zakázky příjemce odkazu, ne doklady jeho zakázek, jiného člověka
 * ani jiné firmy; PDF jen k dokladu, který stránka ukazuje. Faktura bez zakázky je hotová faktura přesunutá pod
 * člověka ({@see PersonDocuments}); odkaz na člověka zatím vydává jen tenhle test (odeslání je #1907).
 */

beforeEach(function () {
    Queue::fake([RenderDocumentPdf::class, ScanFileObject::class]);
    ['company' => $companyId] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
});

function personDocumentsRender(): void
{
    test()->artisan('events:work', ['--once' => true])->assertSuccessful();
    foreach (Queue::pushed(RenderDocumentPdf::class) as $job) {
        app()->call([$job, 'handle']);
    }
}

/** Zákazník zakázky vystavené faktury `$invoice`. */
function personDocumentsCustomer(Company $company, string $invoice): string
{
    return CompanyContext::run($company->id, fn () => JobCustomer::of((string) DocumentDrafts::load($company, $invoice)->job_id));
}

/** Odkaz na člověka `$personId` bez zakázky ve firmě `$company`; vrací token do URL. */
function personDocumentsToken(Company $company, string $personId): string
{
    $token = RandomToken::urlSafe();
    InsideAction::run($company->id, fn () => PortalLink::query()->create(['id' => (string) Str::uuid7(), 'job_id' => null, 'person_id' => $personId, 'token_hash' => hash('sha256', $token)]));

    return $token;
}

function personDocumentsNumber(Company $company, string $document): string
{
    return CompanyContext::run($company->id, fn () => IssuedPayment::of(DocumentDrafts::load($company, $document))->documentNumber);
}

it('odkaz na člověka ukáže jeho fakturu bez zakázky s částkou, QR platbou a PDF, ne doklady jeho zakázek ani cizí', function () {
    $own = CreditNotes::invoice($this->company);
    $customer = personDocumentsCustomer($this->company, $own);
    PersonDocuments::move($this->company, $own, $customer);
    $onJob = CreditNotes::invoice($this->company);
    $foreign = CreditNotes::invoice($this->company);
    PersonDocuments::move($this->company, $foreign, People::create($this->company, 'Eva Cizí', '+420777000333'));
    personDocumentsRender();
    $token = personDocumentsToken($this->company, $customer);

    $this->get("/p/{$token}")->assertOk()
        ->assertSeeInOrder(['Faktura', 'Číslo '.personDocumentsNumber($this->company, $own), 'Celkem k úhradě '.SpokenAmount::of(1513000)])
        ->assertSee('<svg', false)->assertSee('QR platba')->assertDontSee('Zakázka:')
        ->assertDontSee(personDocumentsNumber($this->company, $onJob))->assertDontSee(personDocumentsNumber($this->company, $foreign));

    $this->get("/p/{$token}?pdf={$own}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get("/p/{$token}?pdf={$onJob}")->assertStatus(303)->assertRedirect("/p/{$token}");
    $this->get("/p/{$token}?pdf={$foreign}")->assertStatus(303)->assertRedirect("/p/{$token}");
});

it('odkaz na člověka jiné firmy doklady této firmy neukáže, ani když hádá ID dokladu', function () {
    $own = CreditNotes::invoice($this->company);
    PersonDocuments::move($this->company, $own, personDocumentsCustomer($this->company, $own));
    personDocumentsRender();
    ['company' => $otherId] = CompanyDetailsApi::owner($this);
    $other = Companies::find($otherId);
    $token = personDocumentsToken($other, People::create($other, 'Jan Jiný', '+420777000444'));

    $this->get("/p/{$token}")->assertOk()->assertDontSee(personDocumentsNumber($this->company, $own))->assertDontSee('Faktura');
    $this->get("/p/{$token}?pdf={$own}")->assertStatus(303)->assertRedirect("/p/{$token}");
});

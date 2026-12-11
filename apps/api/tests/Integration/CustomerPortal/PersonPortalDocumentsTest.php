<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Openings\RecordPortalOpening;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Jobs\JobCustomer;
use App\Support\Random\RandomToken;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsideAction;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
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
    ['company' => $companyId, 'user' => $this->user] = CompanyDetailsApi::owner($this);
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

/**
 * Události „otevřel“ dokladu: kdo je zapsal (druh aktéra a jeho ID).
 *
 * @return list<array{actor_kind: string, actor_id: string|null}>
 */
function personDocumentsOpenings(Company $company, string $document): array
{
    return CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'document.opened')->where('aggregate_id', $document)
        ->get(['actor_kind', 'actor_id'])->map(fn (object $row) => ['actor_kind' => $row->actor_kind, 'actor_id' => $row->actor_id])->all());
}

/** Platný odkaz z tokenu `$token`. */
function personDocumentsLink(string $token): PortalLink
{
    return app(PortalLinks::class)->open($token) ?? throw new LogicException('Odkaz neplatí.');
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

it('odkaz zakázky neukáže fakturu jejího zákazníka bez zakázky (regrese)', function () {
    $onJob = CreditNotes::invoice($this->company);
    $customer = personDocumentsCustomer($this->company, $onJob);
    $direct = CreditNotes::invoice($this->company);
    PersonDocuments::move($this->company, $direct, $customer);
    personDocumentsRender();
    $job = (string) DocumentDrafts::load($this->company, $onJob)->job_id;
    $token = app(PortalLinks::class)->issue(Actor::tradesman($this->company->id, $this->user->id), $job, $customer);

    $this->get("/p/{$token}")->assertOk()->assertSee(personDocumentsNumber($this->company, $onJob))
        ->assertDontSee(personDocumentsNumber($this->company, $direct));
    $this->get("/p/{$token}?pdf={$direct}")->assertStatus(303)->assertRedirect("/p/{$token}");
});

it('koncept bez zakázky na člověka stránka odkazu na člověka neukáže, dobropis bez zakázky ano', function () {
    $invoice = CreditNotes::invoice($this->company);
    $customer = personDocumentsCustomer($this->company, $invoice);
    $credit = CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);
    $creditId = (string) $credit->data['document_id'];
    $draft = DocumentDrafts::create($this->company);
    foreach ([$invoice, $creditId, $draft] as $document) {
        PersonDocuments::move($this->company, $document, $customer);
    }
    personDocumentsRender();
    $token = personDocumentsToken($this->company, $customer);

    $this->get("/p/{$token}")->assertOk()->assertSeeInOrder([personDocumentsNumber($this->company, $invoice), personDocumentsNumber($this->company, $creditId)]);
    $this->get("/p/{$token}?pdf={$creditId}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get("/p/{$token}?pdf={$draft}")->assertStatus(303)->assertRedirect("/p/{$token}");
});

it('po sloučení lidí odkaz přejde na výsledného, faktury bez zakázky sloučeného už neukáže', function () {
    $invoice = CreditNotes::invoice($this->company);
    $from = People::create($this->company, 'Petr Sloučený', '+420777000555');
    PersonDocuments::move($this->company, $invoice, $from);
    personDocumentsRender();
    $token = personDocumentsToken($this->company, $from);
    $into = People::create($this->company, 'Petr Výsledný', '+420777000666');

    People::merge($this->company, $from, $into);

    // TODO(#1882): doklad bez zakázky má přejít na výsledného člověka; dnes zůstane u sloučeného a stránka ho neukáže.
    $this->get("/p/{$token}")->assertOk()->assertDontSee(personDocumentsNumber($this->company, $invoice))->assertDontSee('Faktura');
    expect(CompanyContext::run($this->company->id, fn () => PortalLink::query()->where('token_hash', hash('sha256', $token))->value('person_id')))->toBe($into);
});

it('otevření odkazu na člověka zapíše „otevřel“ u jeho faktury bez zakázky jednou, u dokladů jeho zakázek ne', function () {
    $own = CreditNotes::invoice($this->company);
    $customer = personDocumentsCustomer($this->company, $own);
    PersonDocuments::move($this->company, $own, $customer);
    $onJob = CreditNotes::invoice($this->company);
    $token = personDocumentsToken($this->company, $customer);

    $this->get("/p/{$token}")->assertOk();
    $this->get("/p/{$token}")->assertOk();

    expect(personDocumentsOpenings($this->company, $own))->toBe([['actor_kind' => 'customer_link', 'actor_id' => $customer]])
        ->and(personDocumentsOpenings($this->company, $onJob))->toBe([]);
});

it('strop odkazu hlídá zakázku „otevřel“ na obě strany: odkaz zakázky a odkaz na člověka si zápis nevymění', function () {
    $onJob = CreditNotes::invoice($this->company);
    $customer = personDocumentsCustomer($this->company, $onJob);
    $direct = CreditNotes::invoice($this->company);
    PersonDocuments::move($this->company, $direct, $customer);
    $job = (string) DocumentDrafts::load($this->company, $onJob)->job_id;
    $jobLink = personDocumentsLink(app(PortalLinks::class)->issue(Actor::tradesman($this->company->id, $this->user->id), $job, $customer));
    $personLink = personDocumentsLink(personDocumentsToken($this->company, $customer));
    $actor = fn (PortalLink $link): Actor => CompanyContext::run($this->company->id, fn (): Actor => app(PortalLinks::class)->actor($link));

    $personUnderJob = CompanyActions::run($this->company, new RecordPortalOpening($personLink), actor: $actor($jobLink));
    $jobUnderPerson = CompanyActions::run($this->company, new RecordPortalOpening($jobLink), actor: $actor($personLink));

    expect($personUnderJob->rejectionCode(''))->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and($jobUnderPerson->rejectionCode(''))->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and(personDocumentsOpenings($this->company, $onJob))->toBe([])->and(personDocumentsOpenings($this->company, $direct))->toBe([]);
});

it('odkaz na jiného člověka pod aktérem odkazu na člověka skončí odmítnutím rozsahu zákazníka a nic nezapíše', function () {
    $own = CreditNotes::invoice($this->company);
    $customer = personDocumentsCustomer($this->company, $own);
    PersonDocuments::move($this->company, $own, $customer);
    $otherInvoice = CreditNotes::invoice($this->company);
    $other = personDocumentsCustomer($this->company, $otherInvoice);
    PersonDocuments::move($this->company, $otherInvoice, $other);
    $ownLink = personDocumentsLink(personDocumentsToken($this->company, $customer));
    $otherLink = personDocumentsLink(personDocumentsToken($this->company, $other));
    $actor = CompanyContext::run($this->company->id, fn (): Actor => app(PortalLinks::class)->actor($ownLink));

    $result = CompanyActions::run($this->company, new RecordPortalOpening($otherLink), actor: $actor);

    expect($customer)->not->toBe($other)
        ->and($result->rejectionCode(''))->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and(personDocumentsOpenings($this->company, $otherInvoice))->toBe([])->and(personDocumentsOpenings($this->company, $own))->toBe([]);
});

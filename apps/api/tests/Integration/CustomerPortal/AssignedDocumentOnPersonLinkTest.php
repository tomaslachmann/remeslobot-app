<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Openings\RecordPortalOpening;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Actions\AssignDocumentToJob;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\Jobs\JobCustomer;
use App\Support\Random\RandomToken;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsideAction;
use Tests\Support\Appointments;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;

uses(CleanDatabase::class);

/*
 * Faktura přiřazená k zakázce zůstane na odkazu zákazníka (#1918, zakladatel 11. 12. 2026: „Odkaz ji ukazuje dál
 * (Doporučeno)“): faktura bez zakázky, kterou zákazník dostal odkazem na člověka, na něm po přiřazení k zakázce
 * zůstane i s PDF, QR a „otevřel“. Jiné doklady té zakázky odkaz na člověka neukáže a kroky zakázky přes něj dál
 * nejdou. Scéna: faktura `onJob` je od začátku u zakázky zákazníka, faktura `direct` je jeho faktura bez zakázky.
 */

beforeEach(function () {
    Queue::fake([RenderDocumentPdf::class, ScanFileObject::class]);
    ['company' => $companyId, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
});
afterEach(fn () => Outbound::resetClock());

/**
 * Zákazník s fakturou u zakázky a fakturou bez zakázky ve firmě `$company`.
 *
 * @return array{customer: string, job: string, onJob: string, direct: string}
 */
function assignedOnLinkScene(Company $company, ?string $job = null): array
{
    $onJob = $job === null ? CreditNotes::invoice($company) : assignedOnLinkInvoice($company, $job);
    $job = (string) DocumentDrafts::load($company, $onJob)->job_id;
    $customer = CompanyContext::run($company->id, fn () => JobCustomer::of($job));
    $direct = CreditNotes::invoice($company);
    PersonDocuments::move($company, $direct, $customer);

    return ['customer' => $customer, 'job' => $job, 'onJob' => $onJob, 'direct' => $direct];
}

/** Vystavená faktura u zakázky `$job`. */
function assignedOnLinkInvoice(Company $company, string $job): string
{
    $id = DocumentDrafts::create($company, InvoiceType::NAME, $job);
    GoldenDocuments::issue($company, $id, CreditNotes::INVOICE);

    return $id;
}

/** Odkaz na člověka `$personId` bez zakázky; vrací token do URL. */
function assignedOnLinkToken(Company $company, string $personId): string
{
    $token = RandomToken::urlSafe();
    InsideAction::run($company->id, fn () => PortalLink::query()->create(['id' => (string) Str::uuid7(), 'job_id' => null, 'person_id' => $personId, 'token_hash' => hash('sha256', $token)]));

    return $token;
}

function assignedOnLinkAssign(Company $company, string $document, string $job): void
{
    $result = CompanyActions::run($company, new AssignDocumentToJob($document, $job));
    expect($result->ok())->toBeTrue((string) $result->reason);
}

/** Vystavený dobropis k faktuře `$invoice` (o hodinu práce méně); vrací jeho ID. */
function assignedOnLinkCredit(Company $company, string $invoice): string
{
    $credit = CreditNotes::issue($company, $invoice, [CreditNotes::quantity(2, '1')], -65000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);

    return (string) $credit->data['document_id'];
}

function assignedOnLinkRender(): void
{
    test()->artisan('events:work', ['--once' => true])->assertSuccessful();
    foreach (Queue::pushed(RenderDocumentPdf::class) as $job) {
        app()->call([$job, 'handle']);
    }
}

function assignedOnLinkNumber(Company $company, string $document): string
{
    return CompanyContext::run($company->id, fn () => IssuedPayment::of(DocumentDrafts::load($company, $document))->documentNumber);
}

/** @return list<string|null> ID aktérů událostí „otevřel“ dokladu */
function assignedOnLinkOpenings(Company $company, string $document): array
{
    return CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'document.opened')->where('aggregate_id', $document)->pluck('actor_id')->all());
}

it('přiřazená faktura zůstane na odkazu na člověka s QR a PDF, jiná faktura téže zakázky ani cizí ne', function () {
    $scene = assignedOnLinkScene($this->company);
    $foreign = CreditNotes::invoice($this->company);
    $eva = People::create($this->company, 'Eva Cizí', '+420777000333');
    PersonDocuments::move($this->company, $foreign, $eva);
    $token = assignedOnLinkToken($this->company, $scene['customer']);
    $evaLink = assignedOnLinkToken($this->company, $eva);

    assignedOnLinkAssign($this->company, $scene['direct'], $scene['job']);
    assignedOnLinkRender();

    $this->get("/p/{$token}")->assertOk()
        ->assertSee('Číslo '.assignedOnLinkNumber($this->company, $scene['direct']))->assertSee('QR platba')->assertDontSee('Zakázka:')
        ->assertDontSee(assignedOnLinkNumber($this->company, $scene['onJob']))->assertDontSee(assignedOnLinkNumber($this->company, $foreign));
    $this->get("/p/{$token}?pdf={$scene['direct']}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get("/p/{$token}?pdf={$scene['onJob']}")->assertStatus(303)->assertRedirect("/p/{$token}");
    $this->get("/p/{$token}?pdf={$foreign}")->assertStatus(303)->assertRedirect("/p/{$token}");
    $this->get("/p/{$evaLink}")->assertOk()->assertDontSee(assignedOnLinkNumber($this->company, $scene['direct']));
    expect(CompanyContext::run($this->company->id, fn () => DB::table('portal_link_documents')->count()))->toBe(1);
});

it('odkaz zakázky ukáže přiřazenou fakturu jako ostatní doklady zakázky', function () {
    $scene = assignedOnLinkScene($this->company);
    assignedOnLinkToken($this->company, $scene['customer']);

    assignedOnLinkAssign($this->company, $scene['direct'], $scene['job']);
    $token = app(PortalLinks::class)->issue(Actor::tradesman($this->company->id, $this->user->id), $scene['job'], $scene['customer']);

    $this->get("/p/{$token}")->assertOk()->assertSeeInOrder([assignedOnLinkNumber($this->company, $scene['onJob']), assignedOnLinkNumber($this->company, $scene['direct'])]);
});

it('odkaz na člověka vydaný až po přiřazení ani odvolaný odkaz přiřazenou fakturu neukážou', function () {
    $scene = assignedOnLinkScene($this->company);
    $revoked = assignedOnLinkToken($this->company, $scene['customer']);
    $link = app(PortalLinks::class)->open($revoked) ?? throw new LogicException('Odkaz neplatí.');
    expect(app(PortalLinks::class)->revoke(Actor::tradesman($this->company->id, $this->user->id), $link->id)->ok())->toBeTrue();

    assignedOnLinkAssign($this->company, $scene['direct'], $scene['job']);
    $later = assignedOnLinkToken($this->company, $scene['customer']);

    $this->get("/p/{$later}")->assertOk()->assertDontSee(assignedOnLinkNumber($this->company, $scene['direct']));
    $this->get("/p/{$later}?pdf={$scene['direct']}")->assertStatus(303)->assertRedirect("/p/{$later}");
    expect(CompanyContext::run($this->company->id, fn () => DB::table('portal_link_documents')->count()))->toBe(0);
});

it('otevření odkazu na člověka zapíše „otevřel“ u přiřazené faktury, u jiné faktury téže zakázky ne', function () {
    $scene = assignedOnLinkScene($this->company);
    $token = assignedOnLinkToken($this->company, $scene['customer']);

    assignedOnLinkAssign($this->company, $scene['direct'], $scene['job']);
    $this->get("/p/{$token}")->assertOk();
    $this->get("/p/{$token}")->assertOk();

    expect(assignedOnLinkOpenings($this->company, $scene['direct']))->toBe([$scene['customer']])
        ->and(assignedOnLinkOpenings($this->company, $scene['onJob']))->toBe([]);
});

it('aktér odkazu na člověka zůstane po přiřazení bez zakázky: zakázku faktury odmítne, „otevřel“ projde', function () {
    $scene = assignedOnLinkScene($this->company);
    $link = app(PortalLinks::class)->open(assignedOnLinkToken($this->company, $scene['customer'])) ?? throw new LogicException('Odkaz neplatí.');

    assignedOnLinkAssign($this->company, $scene['direct'], $scene['job']);
    $actor = CompanyContext::run($this->company->id, fn (): Actor => app(PortalLinks::class)->actor($link));

    expect($actor->ceiling?->jobId)->toBeNull()
        ->and($actor->ceiling?->jobRefusal(fn () => $scene['job'])?->reasonCode)->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and(CompanyActions::run($this->company, new RecordPortalOpening($link), actor: $actor)->ok())->toBeTrue()
        ->and(assignedOnLinkOpenings($this->company, $scene['direct']))->toBe([$scene['customer']]);
});

it('termín zakázky přiřazené faktury přes odkaz na člověka dál nejde', function () {
    Outbound::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $appointments = Appointments::scene($this->company);
    $scene = assignedOnLinkScene($this->company, $appointments->jobId);
    $held = $appointments->held($appointments->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $token = assignedOnLinkToken($this->company, $scene['customer']);
    assignedOnLinkAssign($this->company, $scene['direct'], $scene['job']);
    $before = $appointments->load($held);

    $this->post("/p/{$token}", ['key' => (string) Str::uuid7(), 'step' => 'confirm', 'subject' => $held, 'version' => $before->version])
        ->assertNotFound()->assertSee('Tento odkaz už neplatí');

    expect($appointments->load($held)->version)->toBe($before->version);
});

it('po sloučení lidí odkaz i přiřazená faktura přejdou na výsledného a stránka ji ukazuje dál', function () {
    $from = People::create($this->company, 'Petr Sloučený', '+420777000555');
    $direct = CreditNotes::invoice($this->company);
    PersonDocuments::move($this->company, $direct, $from);
    $token = assignedOnLinkToken($this->company, $from);
    assignedOnLinkAssign($this->company, $direct, Jobs::create($this->company, $from));
    assignedOnLinkRender();

    People::merge($this->company, $from, People::create($this->company, 'Petr Výsledný', '+420777000666'));

    $this->get("/p/{$token}")->assertOk()->assertSee(assignedOnLinkNumber($this->company, $direct));
    $this->get("/p/{$token}?pdf={$direct}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('po změně zákazníka zakázky mimo aplikaci odkaz na člověka přiřazenou fakturu ani PDF neukáže (fail-closed)', function () {
    $scene = assignedOnLinkScene($this->company);
    $token = assignedOnLinkToken($this->company, $scene['customer']);
    assignedOnLinkAssign($this->company, $scene['direct'], $scene['job']);
    assignedOnLinkRender();
    $other = People::create($this->company, 'Jan Nový', '+420777000444');

    // Aplikace změnu zákazníka zakázky s vystaveným dokladem odmítne; filtr hlídá i zásah mimo ni.
    $refused = Jobs::run($this->company, new ChangeJobCustomer($scene['job'], $other, Jobs::load($this->company, $scene['job'])->version));
    expect($refused->data['code'] ?? null)->toBe('customer_change_blocked');
    DB::connection(Connections::OWNER)->update('update jobs set customer_person_id = ? where company_id = ? and id = ?', [$other, $this->company->id, $scene['job']]);

    $this->get("/p/{$token}")->assertOk()->assertDontSee(assignedOnLinkNumber($this->company, $scene['direct']));
    $this->get("/p/{$token}?pdf={$scene['direct']}")->assertStatus(303)->assertRedirect("/p/{$token}");
});

it('odkaz A živý při přiřazení fakturu nese i po odvolání, odkaz B vydaný potom ji neukáže', function () {
    $scene = assignedOnLinkScene($this->company);
    $first = app(PortalLinks::class)->open(assignedOnLinkToken($this->company, $scene['customer'])) ?? throw new LogicException('Odkaz neplatí.');
    assignedOnLinkAssign($this->company, $scene['direct'], $scene['job']);
    expect(app(PortalLinks::class)->revoke(Actor::tradesman($this->company->id, $this->user->id), $first->id)->ok())->toBeTrue();

    $second = assignedOnLinkToken($this->company, $scene['customer']);

    $this->get("/p/{$second}")->assertOk()->assertDontSee(assignedOnLinkNumber($this->company, $scene['direct']));
    $this->get("/p/{$second}?pdf={$scene['direct']}")->assertStatus(303)->assertRedirect("/p/{$second}");
    $kept = CompanyContext::run($this->company->id, fn () => array_map(fn ($document) => $document->id, PortalLink::query()->findOrFail($first->id)->issuedDocuments()));
    expect($kept)->toBe([$scene['direct']]);
});

it('dobropis vystavený už před přiřazením jde s fakturou a odkaz na člověka ukáže oba', function () {
    $invoice = CreditNotes::invoice($this->company);
    $job = (string) DocumentDrafts::load($this->company, $invoice)->job_id;
    $customer = CompanyContext::run($this->company->id, fn () => JobCustomer::of($job));
    $credit = assignedOnLinkCredit($this->company, $invoice);
    foreach ([$invoice, $credit] as $document) {
        PersonDocuments::move($this->company, $document, $customer);
    }
    $token = assignedOnLinkToken($this->company, $customer);

    assignedOnLinkAssign($this->company, $invoice, $job);
    assignedOnLinkRender();

    $this->get("/p/{$token}")->assertOk()->assertSeeInOrder([assignedOnLinkNumber($this->company, $invoice), assignedOnLinkNumber($this->company, $credit)]);
    $this->get("/p/{$token}?pdf={$credit}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('dobropis k přiřazené faktuře vystavený až po přiřazení odkaz na člověka ukáže, jinou novou fakturu zakázky ne', function () {
    $scene = assignedOnLinkScene($this->company);
    $token = assignedOnLinkToken($this->company, $scene['customer']);
    assignedOnLinkAssign($this->company, $scene['direct'], $scene['job']);

    $credit = assignedOnLinkCredit($this->company, $scene['direct']);
    $later = assignedOnLinkInvoice($this->company, $scene['job']);
    assignedOnLinkRender();

    // Dobropis má vlastní číselnou řadu, takže čísla faktur a dobropisu se překrývají; co stránka ukazuje, říká odkaz.
    $link = app(PortalLinks::class)->open($token) ?? throw new LogicException('Odkaz neplatí.');
    $shown = CompanyContext::run($this->company->id, fn () => array_map(fn ($document) => $document->id, $link->issuedDocuments()));
    expect($shown)->toBe([$scene['direct'], $credit]);
    $this->get("/p/{$token}")->assertOk()->assertSeeInOrder([assignedOnLinkNumber($this->company, $scene['direct']), assignedOnLinkNumber($this->company, $credit)]);
    $this->get("/p/{$token}?pdf={$credit}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get("/p/{$token}?pdf={$later}")->assertStatus(303)->assertRedirect("/p/{$token}");
});

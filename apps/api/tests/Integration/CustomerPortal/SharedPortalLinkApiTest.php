<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\Pdf\RenderHandoverPdf;
use App\Domain\HandoverProtocols\Signing\HandoverSignatureRetention;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Pdf\RenderQuotePdf;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\TestCase;

/*
 * Odkaz do portálu ke sdílení u dokladu (#2047; zakladatel 15. 12. 2026: „Tlačítko Sdílet v mobilu (Doporučeno)“):
 * řemeslník si odkaz vyžádá a pošle ho zákazníkovi sám. Vydá se týž odkaz jako ve zprávě s dokladem.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | vystavená faktura, dobropis, odeslaná nabídka, podepsaný protokol | 200 s adresou; stránka portálu ji otevře |
 * | opakování se stejným `Idempotency-Key` | týž odkaz, nový nevznikne |
 * | jiný klíč u dokladu bez zakázky | týž odkaz na člověka (jeden na firmu) |
 * | koncept faktury, neodeslaná nabídka, nepodepsaný protokol, neexistující ID, doklad jiné firmy | 404 |
 * | firma, ve které uživatel není | 404 |
 * | zákazník bez místnosti i bez kontaktu | 200, nic se neposílá |
 * | zakázka skončila před víc než 90 dny | 422 `portal_link_expired`, odkaz nevznikne |
 * | týž klíč pro doklad jiné zakázky | 422 `idempotency_key_reused`, odkaz nevznikne |
 * | odkaz na člověka s otiskem z vyřazeného klíče | 422 `portal_link_unavailable`, ne text o zakázce |
 */

uses(CleanDatabase::class);

const SHARED_PORTAL_LINK_PATH = '/companies/{company}/portal-links';

beforeEach(function () {
    FileFixtures::bindRetention();
    $this->travelTo('2026-12-12 15:30:00');
    Queue::fake([ScanFileObject::class, RenderHandoverPdf::class, RenderDocumentPdf::class, RenderQuotePdf::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    ['token' => $this->token, 'company' => $companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
    $this->tradesman = Actor::tradesman($companyId, (string) $user->id);
});

/** @return TestResponse<Response> */
function sharedPortalLink(TestCase $test, string $record, ?string $key = null, ?string $company = null): TestResponse
{
    return $test->withToken($test->token)->postJson('/api/companies/'.($company ?? $test->company->id).'/portal-links', ['record_id' => $record], IdempotencyKey::header($key));
}

/** Stránka portálu z adresy odkazu. */
function sharedPortalPage(TestCase $test, string $url): TestResponse
{
    return $test->get((string) parse_url($url, PHP_URL_PATH));
}

function sharedPortalLinkCount(Company $company): int
{
    return CompanyContext::run($company->id, fn (): int => DB::table('portal_links')->count());
}

/** Protokol zakázky `$job`; podepsaný zákazníkem prstem (`$signed`), podpis zakázku dokončí. */
function sharedPortalProtocol(TestCase $test, string $job, bool $signed = true): string
{
    $content = new HandoverContent('Obklad koupelny a nová baterie.', null, []);
    $id = CompanyActions::string(CompanyActions::run($test->company, new DraftHandoverProtocol($job, $content), actor: $test->tradesman)->data['protocol_id'] ?? null, 'Protokol nevznikl.');
    if ($signed) {
        $signature = app(Files::class)->storeTrusted(Actor::system($test->company->id), FileFixtures::stream(FileFixtures::png('podpis')), 'job', $job, HandoverSignatureRetention::NAME);
        expect(CompanyActions::run($test->company, new SignHandoverProtocol($id, 1, $signature), actor: $test->tradesman)->ok())->toBeTrue();
    }

    return $id;
}

it('vystavená faktura: adresa odkazu do portálu zakázky, stránka ji otevře a ukáže fakturu', function () {
    $invoice = CreditNotes::invoice($this->company);

    $response = sharedPortalLink($this, $invoice)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    sharedPortalPage($this, (string) $response->json('url'))->assertOk()->assertSee('Koupelna Nováková');
    ApiContract::matches($response, 'POST', SHARED_PORTAL_LINK_PATH);
});

it('dobropis: adresa odkazu do portálu jeho zakázky', function () {
    $invoice = CreditNotes::invoice($this->company);
    $credit = CreditNotes::draft($this->company, $invoice);
    expect(CreditNotes::run($this->company, IssueCreditNote::direct($credit, 1, [CreditNotes::quantity(2, '1')], -65000, CreditNotes::REASON))->ok())->toBeTrue();

    $url = (string) sharedPortalLink($this, $credit)->assertOk()->json('url');

    sharedPortalPage($this, $url)->assertOk();
});

it('odeslaná nabídka ano, neodeslaná 404', function () {
    $quote = Quotes::create($this->company);
    sharedPortalLink($this, $quote)->assertNotFound();
    expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();

    $url = (string) sharedPortalLink($this, $quote)->assertOk()->json('url');

    sharedPortalPage($this, $url)->assertOk()->assertSee('Pokládka vinylu');
});

it('podepsaný předávací protokol ano, nepodepsaný 404', function () {
    $job = DocumentDrafts::job($this->company);
    $unsigned = sharedPortalProtocol($this, $job, signed: false);
    sharedPortalLink($this, $unsigned)->assertNotFound();
    $signed = sharedPortalProtocol($this, DocumentDrafts::job($this->company));

    $url = (string) sharedPortalLink($this, $signed)->assertOk()->json('url');

    sharedPortalPage($this, $url)->assertOk();
});

it('opakování se stejným klíčem vrátí týž odkaz a nový nevznikne', function () {
    $invoice = CreditNotes::invoice($this->company);
    $key = (string) Str::uuid7();

    $first = sharedPortalLink($this, $invoice, $key)->assertOk()->json('url');
    $count = sharedPortalLinkCount($this->company);
    $again = sharedPortalLink($this, $invoice, $key)->assertOk()->json('url');

    expect($again)->toBe($first)->and(sharedPortalLinkCount($this->company))->toBe($count)->and($count)->toBe(1);
});

it('doklad bez zakázky: odkaz na člověka, i s jiným klíčem týž', function () {
    $invoice = CreditNotes::invoice($this->company);
    $customer = (string) Jobs::load($this->company, (string) DocumentDrafts::load($this->company, $invoice)->job_id)->customer_person_id;
    PersonDocuments::move($this->company, $invoice, $customer);

    $first = (string) sharedPortalLink($this, $invoice)->assertOk()->json('url');
    $again = sharedPortalLink($this, $invoice)->assertOk()->json('url');

    expect($again)->toBe($first)->and(sharedPortalLinkCount($this->company))->toBe(1);
    sharedPortalPage($this, $first)->assertOk();
});

it('koncept faktury, neexistující ID a doklad jiné firmy jsou 404 a odkaz nevznikne', function () {
    $draft = DocumentDrafts::create($this->company);
    $other = Companies::create('Cizí firma');
    $foreign = CreditNotes::invoice($other);

    sharedPortalLink($this, $draft)->assertNotFound();
    sharedPortalLink($this, (string) Str::uuid7())->assertNotFound();
    sharedPortalLink($this, $foreign)->assertNotFound();

    expect(sharedPortalLinkCount($this->company))->toBe(0)->and(sharedPortalLinkCount($other))->toBe(0);
});

it('firma, ve které uživatel není, je 404 i s jejím dokladem', function () {
    ['company' => $otherId] = CompanyDetailsApi::owner($this);
    $other = Companies::find($otherId);
    $foreign = CreditNotes::invoice($other);

    sharedPortalLink($this, $foreign, company: $otherId)->assertNotFound();

    expect(sharedPortalLinkCount($other))->toBe(0);
});

it('ID, které není UUID, je 422', function () {
    sharedPortalLink($this, 'faktura-1')->assertUnprocessable();
});

it('zákazník bez místnosti i bez kontaktu dostane odkaz od řemeslníka, nic se neposílá', function () {
    $person = (string) People::run($this->company, new CreatePerson('Karel Dvořák', roles: [PersonRole::Customer]))->data['person_id'];
    $invoice = DocumentDrafts::create($this->company, job: Jobs::create($this->company, $person, 'Plot Dvořák'));
    GoldenDocuments::issue($this->company, $invoice, CreditNotes::INVOICE);

    $url = (string) sharedPortalLink($this, $invoice)->assertOk()->json('url');

    sharedPortalPage($this, $url)->assertOk()->assertSee('Plot Dvořák');
    expect(CompanyActions::count($this->company, 'rooms'))->toBe(0)->and(CompanyActions::count($this->company, 'room_messages'))->toBe(0);
});

it('zakázka skončená před víc než 90 dny je 422 portal_link_expired a odkaz nevznikne', function () {
    $job = DocumentDrafts::job($this->company);
    $protocol = sharedPortalProtocol($this, $job);
    // Podpis zakázku dokončil; konec zakázky je její poslední změna.
    DB::connection(Connections::OWNER)->table('jobs')->where('id', $job)->update(['updated_at' => now()->subDays(91)]);

    $response = sharedPortalLink($this, $protocol)->assertUnprocessable();

    expect($response->json('code'))->toBe('portal_link_expired')->and(sharedPortalLinkCount($this->company))->toBe(0);
});

it('nabídka jiné firmy je 404', function () {
    $other = Companies::create('Cizí firma');
    $job = Jobs::create($other, People::create($other, 'Jan Novák', '777999888'));
    $quote = (string) CompanyActions::run($other, new CreateQuote($job, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($other, SendQuote::direct($quote, 1))->ok())->toBeTrue();

    sharedPortalLink($this, $quote)->assertNotFound();
});

it('týž klíč pro doklad jiné zakázky je 422 idempotency_key_reused a druhý odkaz nevznikne', function () {
    $key = (string) Str::uuid7();
    sharedPortalLink($this, CreditNotes::invoice($this->company), $key)->assertOk();

    $response = sharedPortalLink($this, CreditNotes::invoice($this->company), $key)->assertUnprocessable();

    expect($response->json('code'))->toBe('idempotency_key_reused')->and(sharedPortalLinkCount($this->company))->toBe(1);
});

it('podepsaný protokol jiné firmy je 404', function () {
    $own = ['company' => $this->company, 'tradesman' => $this->tradesman];
    ['company' => $otherId, 'user' => $otherUser] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($otherId);
    $this->tradesman = Actor::tradesman($otherId, (string) $otherUser->id);
    $foreign = sharedPortalProtocol($this, DocumentDrafts::job($this->company));
    ['company' => $this->company, 'tradesman' => $this->tradesman] = $own;

    sharedPortalLink($this, $foreign)->assertNotFound();

    expect(sharedPortalLinkCount($this->company))->toBe(0);
});

it('odkaz na člověka s otiskem z vyřazeného klíče je 422 portal_link_unavailable, ne text o zakázce', function () {
    $invoice = CreditNotes::invoice($this->company);
    $customer = (string) Jobs::load($this->company, (string) DocumentDrafts::load($this->company, $invoice)->job_id)->customer_person_id;
    PersonDocuments::move($this->company, $invoice, $customer);
    config(['portal.link_key' => str_repeat('a', 32), 'portal.previous_link_keys' => []]);
    sharedPortalLink($this, $invoice)->assertOk();
    config(['portal.link_key' => str_repeat('b', 32)]);

    $response = sharedPortalLink($this, $invoice)->assertUnprocessable();

    expect($response->json('code'))->toBe('portal_link_unavailable')
        ->and($response->json('message'))->toBe('Odkaz do portálu teď vydat nejde.')
        ->and(sharedPortalLinkCount($this->company))->toBe(1);
});

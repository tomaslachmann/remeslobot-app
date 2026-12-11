<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Openings\Documents\DocumentOpened;
use App\Domain\CustomerPortal\Openings\PortalOpening;
use App\Domain\CustomerPortal\Openings\PortalOpenings;
use App\Domain\CustomerPortal\Openings\RecordPortalOpening;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\PaymentQr\DocumentQr;
use App\Domain\Documents\PaymentQr\QrImage;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Jobs\JobCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;

uses(CleanDatabase::class);

/*
 * Faktura v portálu (tabulka chování #278): oddíl vystavených dokladů zakázky odkazu s částkou, stavem úhrady, QR
 * platbou a PDF ke stažení za odkaz, a „otevřel“ v logu dokladu při prvním otevření. Render PDF je fake (phpunit.xml)
 * a běží jobem z konzumenta `document.issued` (#1452) jako v `DocumentPdfReadTest`.
 */

beforeEach(function () {
    Queue::fake([RenderDocumentPdf::class, ScanFileObject::class]);
    ['token' => $this->apiToken, 'company' => $companyId, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
});

/** Vyrenderuje PDF všech vystavených dokladů, které čekají na render. */
function portalDocumentsRender(): void
{
    test()->artisan('events:work', ['--once' => true])->assertSuccessful();
    foreach (Queue::pushed(RenderDocumentPdf::class) as $job) {
        app()->call([$job, 'handle']);
    }
}

/** Odkaz do portálu zakázky dokladu `$document` pro jejího zákazníka. */
function portalDocumentsLink(Company $company, string $userId, string $document): string
{
    $job = DocumentDrafts::load($company, $document)->job_id;
    $customer = CompanyContext::run($company->id, fn () => JobCustomer::of($job));

    return app(PortalLinks::class)->issue(Actor::tradesman($company->id, $userId), $job, $customer);
}

function portalDocumentsNumber(Company $company, string $document): string
{
    return CompanyContext::run($company->id, fn () => IssuedPayment::of(DocumentDrafts::load($company, $document))->documentNumber);
}

/** QR platba dokladu, jak ji má jeho PDF (celá částka k úhradě), jako SVG na stránce. */
function portalDocumentsQr(Company $company, string $document): string
{
    $spayd = CompanyContext::run($company->id, fn () => DocumentQr::of(DocumentDrafts::load($company, $document))) ?? throw new LogicException('Doklad QR platbu nemá.');

    return QrImage::svg($spayd);
}

/** Platba řemeslníka `$userId` k dokladu `$document`; bez částky celý zbytek. */
function portalDocumentsPay(Company $company, string $userId, string $document, ?int $amount = null): void
{
    $paid = CompanyActions::run($company, new RecordManualPayment($document, $amount), actor: Actor::tradesman($company->id, $userId));
    expect($paid->ok())->toBeTrue((string) $paid->reason);
}

/** Odkazy „Stáhnout PDF“ na stránce, jak je vykreslila. */
function portalDocumentsPdfLinks(TestResponse $page): array
{
    $html = new DOMDocument;
    @$html->loadHTML('<?xml encoding="utf-8"?>'.$page->content());

    return array_values(array_map(fn (DOMElement $a) => $a->getAttribute('href'), iterator_to_array((new DOMXPath($html))->query('//a[@download]') ?: [])));
}

/**
 * Události „otevřel“ dokladu: kdo je zapsal (druh aktéra a jeho ID).
 *
 * @return list<array{actor_kind: string, actor_id: string|null}>
 */
function portalDocumentsOpenings(Company $company, string $document): array
{
    return CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'document.opened')->where('aggregate_id', $document)
        ->get(['actor_kind', 'actor_id'])->map(fn (object $row) => ['actor_kind' => $row->actor_kind, 'actor_id' => $row->actor_id])->all());
}

it('zákazník otevře odkaz: oddíl s fakturou, částkou, splatností, stavem, QR platbou a PDF ke stažení', function () {
    $invoice = CreditNotes::invoice($this->company);
    portalDocumentsRender();
    $token = portalDocumentsLink($this->company, $this->user->id, $invoice);

    $page = $this->get("/p/{$token}")->assertOk()
        ->assertSeeInOrder(['Faktura', 'Číslo '.portalDocumentsNumber($this->company, $invoice), 'Celkem k úhradě '.SpokenAmount::of(1513000), 'Splatnost', 'Zbývá zaplatit '.SpokenAmount::of(1513000)])
        ->assertSee('<svg', false)->assertSee('QR platba')->assertSee('variabilní symbol')->assertDontSee('PDF se připravuje')->assertDontSee($token, false);
    expect(portalDocumentsPdfLinks($page))->toBe(["?pdf={$invoice}"]);

    $pdf = $this->get("/p/{$token}?pdf={$invoice}")->assertOk()->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
    $stored = CompanyContext::run($this->company->id, fn () => DB::table('document_renders')->where('document_id', $invoice)->value('sha256'));
    expect(hash('sha256', $pdf->streamedContent()))->toBe($stored);
});

it('PDF ještě není hotové: faktura a QR, u PDF „připravuje se“ a stažení vrátí na stránku', function () {
    $invoice = CreditNotes::invoice($this->company);
    $token = portalDocumentsLink($this->company, $this->user->id, $invoice);

    $page = $this->get("/p/{$token}")->assertOk()->assertSee('Faktura')->assertSee('<svg', false)->assertSee('PDF se připravuje.');
    expect(portalDocumentsPdfLinks($page))->toBe([]);
    $this->get("/p/{$token}?pdf={$invoice}")->assertStatus(303)->assertRedirect("/p/{$token}");
});

it('první otevření zapíše „otevřel“ jednou za zákazníka; řemeslník v aplikaci ani stažení PDF ho nezapíšou', function () {
    $invoice = CreditNotes::invoice($this->company);
    portalDocumentsRender();
    $token = portalDocumentsLink($this->company, $this->user->id, $invoice);

    $this->withToken($this->apiToken)->get("/api/companies/{$this->company->id}/documents/{$invoice}/pdf")->assertOk();
    $this->withoutToken()->get("/p/{$token}?pdf={$invoice}")->assertOk();
    expect(portalDocumentsOpenings($this->company, $invoice))->toBe([]);

    $this->get("/p/{$token}")->assertOk();
    $this->get("/p/{$token}")->assertOk();
    $customer = CompanyContext::run($this->company->id, fn () => JobCustomer::of(DocumentDrafts::load($this->company, $invoice)->job_id));

    expect(portalDocumentsOpenings($this->company, $invoice))->toBe([['actor_kind' => 'customer_link', 'actor_id' => $customer]]);
});

it('doklad vystavený po prvním otevření dostane vlastní „otevřel“ při dalším otevření, starší už ne', function () {
    $invoice = CreditNotes::invoice($this->company);
    $token = portalDocumentsLink($this->company, $this->user->id, $invoice);
    $this->get("/p/{$token}")->assertOk();

    $credit = CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);
    $this->get("/p/{$token}")->assertOk();

    expect(portalDocumentsOpenings($this->company, $invoice))->toHaveCount(1)
        ->and(portalDocumentsOpenings($this->company, (string) $credit->data['document_id']))->toHaveCount(1);
});

it('„otevřel“ zapisuje jen zákazník přes odkaz, ne řemeslník ani parťák', function (Closure $actor) {
    $invoice = CreditNotes::invoice($this->company);
    $link = app(PortalLinks::class)->open(portalDocumentsLink($this->company, $this->user->id, $invoice)) ?? throw new LogicException('Odkaz neplatí.');

    $result = CompanyActions::run($this->company, new RecordPortalOpening($link), actor: $actor($this->company, $this->user->id));

    expect($result->ok())->toBeFalse()->and(portalDocumentsOpenings($this->company, $invoice))->toBe([]);
})->with([
    'řemeslník' => [fn (Company $company, string $user) => Actor::tradesman($company->id, $user)],
    'parťák' => [fn (Company $company, string $user) => Actor::assistant($company->id)],
]);

it('dobropis je v oddíle s částkou dobropisu a bez QR (nemá ho ani v PDF); faktura dál ukáže svůj QR a zbytek', function () {
    $invoice = CreditNotes::invoice($this->company);
    $credit = CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);
    $creditId = (string) $credit->data['document_id'];
    $token = portalDocumentsLink($this->company, $this->user->id, $invoice);
    $outstanding = CompanyContext::run($this->company->id, fn () => DocumentBilling::outstanding(DocumentDrafts::load($this->company, $invoice)));

    $page = $this->get("/p/{$token}")->assertOk()
        ->assertSeeInOrder(['Faktura', 'Zbývá zaplatit '.SpokenAmount::of($outstanding), portalDocumentsQr($this->company, $invoice), 'Dobropis', 'Číslo '.portalDocumentsNumber($this->company, $creditId), 'Částka dobropisu '.SpokenAmount::of(-65000)], false);

    expect($outstanding)->toBe(1513000 - 65000)->and(substr_count($page->content(), '<svg'))->toBe(1)
        ->and(CompanyContext::run($this->company->id, fn () => DocumentQr::of(DocumentDrafts::load($this->company, $creditId))))->toBeNull();
});

it('částečně zaplacená faktura: QR na celou částku jako v PDF, splatnost, účet a řádek se zaplaceným i zbytkem', function () {
    $invoice = CreditNotes::invoice($this->company);
    portalDocumentsPay($this->company, $this->user->id, $invoice, 500000);
    $token = portalDocumentsLink($this->company, $this->user->id, $invoice);

    $this->get("/p/{$token}")->assertOk()
        ->assertSeeInOrder(['Faktura', 'Celkem k úhradě '.SpokenAmount::of(1513000), 'Splatnost', 'Zaplaceno '.SpokenAmount::of(500000).', zbývá zaplatit '.SpokenAmount::of(1013000).'.',
            portalDocumentsQr($this->company, $invoice), 'variabilní symbol'], false);
});

it('uhrazená faktura: QR, splatnost i účet dál jako v PDF, stav „Uhrazeno“', function () {
    $invoice = CreditNotes::invoice($this->company);
    portalDocumentsPay($this->company, $this->user->id, $invoice);
    $token = portalDocumentsLink($this->company, $this->user->id, $invoice);

    $this->get("/p/{$token}")->assertOk()
        ->assertSeeInOrder(['Faktura', 'Celkem k úhradě '.SpokenAmount::of(1513000), 'Splatnost', 'Uhrazeno. Děkujeme.', portalDocumentsQr($this->company, $invoice), 'variabilní symbol'], false)
        ->assertDontSee('Zbývá zaplatit');
});

it('koncept ani doklad jiné zakázky téhož zákazníka zákazník nevidí, nestáhne ani neotevře', function () {
    $invoice = CreditNotes::invoice($this->company);
    $job = DocumentDrafts::load($this->company, $invoice)->job_id;
    $draft = DocumentDrafts::create($this->company, job: $job);
    $other = CreditNotes::invoice($this->company);
    portalDocumentsRender();
    $token = portalDocumentsLink($this->company, $this->user->id, $invoice);

    $page = $this->get("/p/{$token}")->assertOk()->assertDontSee(portalDocumentsNumber($this->company, $other));
    expect(portalDocumentsPdfLinks($page))->toBe(["?pdf={$invoice}"]);
    foreach ([$draft, $other, (string) Str::uuid7(), 'nesmysl'] as $guess) {
        $this->get("/p/{$token}?pdf={$guess}")->assertStatus(303)->assertRedirect("/p/{$token}");
    }
    expect(portalDocumentsOpenings($this->company, $draft))->toBe([])->and(portalDocumentsOpenings($this->company, $other))->toBe([])
        ->and(portalDocumentsOpenings($this->company, $invoice))->toHaveCount(1);
});

it('izolace firem: doklad jiné firmy se přes vlastní odkaz neukáže ani nestáhne', function () {
    $own = CreditNotes::invoice($this->company);
    ['company' => $otherId] = CompanyDetailsApi::owner($this);
    $other = Companies::find($otherId);
    $foreign = CreditNotes::invoice($other);
    portalDocumentsRender();
    $token = portalDocumentsLink($this->company, $this->user->id, $own);

    $page = $this->get("/p/{$token}")->assertOk();
    expect(portalDocumentsPdfLinks($page))->toBe(["?pdf={$own}"]);
    $this->get("/p/{$token}?pdf={$foreign}")->assertStatus(303);
    expect(portalDocumentsOpenings($other, $foreign))->toBe([]);
});

it('zrušený nebo neplatný odkaz: stránka „odkaz neplatí“, žádné PDF a žádné „otevřel“', function () {
    $invoice = CreditNotes::invoice($this->company);
    portalDocumentsRender();
    $token = portalDocumentsLink($this->company, $this->user->id, $invoice);
    $linkId = (string) app(PortalLinks::class)->open($token)?->id;
    expect(app(PortalLinks::class)->revoke(Actor::tradesman($this->company->id, $this->user->id), $linkId)->ok())->toBeTrue();
    $invalid = $this->get('/p/neplatny-odkaz')->assertNotFound()->content();

    foreach (["/p/{$token}", "/p/{$token}?pdf={$invoice}", "/p/neplatny-odkaz?pdf={$invoice}"] as $url) {
        expect($this->get($url)->assertNotFound()->assertHeader('Content-Type', 'text/html; charset=utf-8')->content())->toBe($invalid);
    }
    expect(portalDocumentsOpenings($this->company, $invoice))->toBe([]);
});

it('faktura celá pokrytá dobropisem bez platby: QR jako v PDF a „Nic nezbývá zaplatit.“, ne poděkování za úhradu', function () {
    $invoice = CreditNotes::invoice($this->company);
    $credit = CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(1, '1'), CreditNotes::quantity(2, '8')], -1513000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);
    $token = portalDocumentsLink($this->company, $this->user->id, $invoice);

    $this->get("/p/{$token}")->assertOk()->assertSeeInOrder(['Faktura', 'Nic nezbývá zaplatit.', portalDocumentsQr($this->company, $invoice), 'Dobropis'], false)
        ->assertDontSee('Uhrazeno')->assertDontSee('Zbývá zaplatit');
});

it('akce „otevřel“ spuštěná dvakrát přímo, mimo předkontrolu, zapíše událost jednou', function () {
    $invoice = CreditNotes::invoice($this->company);
    $token = portalDocumentsLink($this->company, $this->user->id, $invoice);
    $link = app(PortalLinks::class)->open($token) ?? throw new LogicException('Odkaz neplatí.');
    $actor = CompanyContext::run($this->company->id, fn () => app(PortalLinks::class)->actor($link));

    $first = CompanyActions::run($this->company, new RecordPortalOpening($link), actor: $actor);
    $second = CompanyActions::run($this->company, new RecordPortalOpening($link), actor: $actor);

    expect($first->data['opened'] ?? null)->toBe([$invoice])->and($second->data['opened'] ?? null)->toBe([])
        ->and(portalDocumentsOpenings($this->company, $invoice))->toHaveCount(1);
});

it('selhání zápisu „otevřel“ se nahlásí a stránku zákazník dostane', function () {
    Exceptions::fake();
    $invoice = CreditNotes::invoice($this->company);
    $token = portalDocumentsLink($this->company, $this->user->id, $invoice);
    app()->instance(PortalOpenings::class, new PortalOpenings([new class implements PortalOpening
    {
        public function name(): string
        {
            return 'failing';
        }

        public function event(): string
        {
            return DocumentOpened::class;
        }

        public function shown(PortalLink $link): array
        {
            return [(string) Str::uuid7()];
        }

        public function record(ActionContext $context, string $subjectId): void
        {
            throw new RuntimeException('Zápis „otevřel“ selhal.');
        }
    }]));

    $this->get("/p/{$token}")->assertOk()->assertSee('Faktura');

    Exceptions::assertReported(RuntimeException::class);
});

it('předběžné načtení „otevřel“ nezapíše, stránku dostane; běžné otevření pak ano', function (string $method, array $headers) {
    $invoice = CreditNotes::invoice($this->company);
    $token = portalDocumentsLink($this->company, $this->user->id, $invoice);

    $this->call($method, "/p/{$token}", server: $this->transformHeadersToServerVars($headers))->assertOk();
    expect(portalDocumentsOpenings($this->company, $invoice))->toBe([]);

    $this->get("/p/{$token}")->assertOk();
    expect(portalDocumentsOpenings($this->company, $invoice))->toHaveCount(1);
})->with([
    'Purpose: prefetch' => ['GET', ['Purpose' => 'prefetch']],
    'Sec-Purpose: prefetch;prerender' => ['GET', ['Sec-Purpose' => 'prefetch;prerender']],
    'X-Moz: prefetch' => ['GET', ['X-Moz' => 'prefetch']],
    'HEAD' => ['HEAD', []],
]);

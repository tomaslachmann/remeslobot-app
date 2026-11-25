<?php

use App\Domain\Actions\Actor;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Pdf\Fake\FakeRenderer;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\ScanStatus;
use App\Domain\Jobs\JobCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Files\FileFixtures;

uses(CleanDatabase::class);

/*
 * Čtení PDF vystaveného dokladu v aplikaci (tabulka testů #1453). Render je fake (phpunit.xml) a běží jobem
 * z konzumenta `document.issued` (#1452); čtení samo nic nerenderuje.
 */

beforeEach(function () {
    Queue::fake([RenderDocumentPdf::class, ScanFileObject::class]);
    ['token' => $this->token, 'company' => $this->companyId, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($this->companyId);
    $this->fake = app(FakeRenderer::class);
    $this->path = '/companies/{company}/documents/{document}/pdf';
    $this->get = fn (string $document, ?string $company = null, ?string $token = null): TestResponse => $this->withToken($token ?? $this->token)
        ->withHeader('Accept', 'application/json')->get('/api/companies/'.($company ?? $this->companyId)."/documents/{$document}/pdf");
    $this->render = function (): void {
        test()->artisan('events:work', ['--once' => true])->assertSuccessful();
        foreach (Queue::pushed(RenderDocumentPdf::class) as $job) {
            app()->call([$job, 'handle']);
        }
    };
    $this->notFound = function (TestResponse $response): void {
        $response->assertNotFound();
        ApiContract::matches($response, 'get', $this->path);
    };
});

it('hotový zkontrolovaný soubor: application/pdf, uložené bajty a při čtení se nic nerenderuje', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    ($this->render)();
    $rendered = count($this->fake->rendered);

    $response = ($this->get)($id);

    $number = CompanyContext::run($this->companyId, fn () => IssuedPayment::of(DocumentDrafts::load($this->company, $id))->documentNumber);
    $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Disposition', "inline; filename={$number}.pdf");
    $stored = CompanyContext::run($this->companyId, fn () => DB::table('document_renders')->where('document_id', $id)->value('sha256'));
    expect($number)->toMatch('/^[0-9]{10}$/')->and($response->streamedContent())->toStartWith('%PDF-')
        ->and(hash('sha256', $response->streamedContent()))->toBe($stored)
        ->and($this->fake->rendered)->toHaveCount($rendered);
});

it('dobropis: jméno souboru je jeho tištěné číslo s předponou D', function () {
    $invoice = CreditNotes::invoice($this->company);
    $credit = CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);
    $id = (string) $credit->data['document_id'];
    ($this->render)();

    $response = ($this->get)($id);

    $number = CompanyContext::run($this->companyId, fn () => IssuedPayment::of(DocumentDrafts::load($this->company, $id))->documentNumber);
    $response->assertOk()->assertHeader('Content-Disposition', "inline; filename={$number}.pdf");
    expect($number)->toMatch('/^D[0-9]{10}$/')->and($response->streamedContent())->toStartWith('%PDF-');
});

it('před renderem je 404 a čtení PDF nevyrenderuje', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);

    ($this->notFound)(($this->get)($id));
    expect($this->fake->rendered)->toBe([])
        ->and(CompanyContext::run($this->companyId, fn () => DB::table('document_renders')->count()))->toBe(0);
});

it('před kontrolou virů je 404, po čisté kontrole PDF jde přečíst', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    // Render z jobu je důvěryhodný a čistý hned; nezkontrolovaný soubor v renderu tu vznikne zápisem mimo aplikaci.
    $pdf = "%PDF-1.7\nnezkontrolovaný render";
    $fileId = app(Files::class)->storeIncoming(Actor::system($this->companyId), FileFixtures::stream($pdf), 'document', $id, 'document');
    DB::connection(Connections::OWNER)->table('document_renders')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $this->companyId, 'document_id' => $id, 'file_id' => $fileId,
        'sha256' => hash('sha256', $pdf), 'template_version' => str_repeat('a', 64), 'renderer_version' => 'fake', 'rendered_at' => now(),
    ]);

    ($this->notFound)(($this->get)($id));

    app(Files::class)->recordScan(Actor::system($this->companyId), $fileId, ScanStatus::Clean);
    expect(($this->get)($id)->assertOk()->streamedContent())->toBe($pdf);
});

it('koncept a neexistující doklad jsou 404', function () {
    $draft = DocumentDrafts::create($this->company);
    ($this->render)();

    ($this->notFound)(($this->get)($draft));
    ($this->notFound)(($this->get)((string) Str::uuid7()));
});

it('cizí firma: doklad jiné firmy je pro jejího uživatele 404 a do cizí firmy se nedostane', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    ($this->render)();
    ['token' => $otherToken, 'company' => $otherCompany] = CompanyDetailsApi::owner($this);

    ($this->notFound)(($this->get)($id, $otherCompany, $otherToken));
    ($this->notFound)(($this->get)($id, $this->companyId, $otherToken));
    expect(($this->get)($id)->getStatusCode())->toBe(200);
});

it('nepřihlášený dostane 401 a zákazník s odkazem do portálu se k PDF nedostane', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    ($this->render)();
    $job = DocumentDrafts::load($this->company, $id)->job_id;
    $customer = CompanyContext::run($this->companyId, fn () => JobCustomer::of($job));
    $portal = app(PortalLinks::class)->issue(Actor::tradesman($this->companyId, $this->user->id), $job, $customer);

    $anonymous = $this->withoutToken()->withHeader('Accept', 'application/json')->get("/api/companies/{$this->companyId}/documents/{$id}/pdf");
    $anonymous->assertUnauthorized();
    ApiContract::matches($anonymous, 'get', $this->path);
    ($this->get)($id, token: $portal)->assertUnauthorized();
    expect(($this->get)($id)->getStatusCode())->toBe(200);
});

it('kontrakt: PDF je binární application/pdf, nenalezené 404', function () {
    // Stejný kontrakt jako `ApiContract` (v Dockeru `OPENAPI_CONTRACT`); ten ověřuje jen JSON, PDF je binární.
    $file = getenv('OPENAPI_CONTRACT') ?: base_path('../../packages/contracts/openapi.json');
    $operation = json_decode((string) file_get_contents($file), true)['paths']['/companies/{company}/documents/{document}/pdf']['get'];

    expect($operation['responses']['200']['content']['application/pdf']['schema'])->toBe(['type' => 'string', 'format' => 'binary'])
        ->and($operation['responses'])->toHaveKey('404');
});

<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Openings\RecordPortalOpening;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Pdf\Fake\FakeRenderer;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Actions\RunStatement;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

uses(CleanDatabase::class);

/*
 * Příběh vystaveného dokladu (#1511, tabulka chování z ticketu): kroky čte z logu událostí, nic nezapisuje.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | vystaveno a odesláno SMS | `issued` a `sent` s kanálem `sms`, každý se svým časem v pásmu firmy |
 * | PDF vyrenderované | `pdf_ready` |
 * | zákazník otevřel portál dvakrát | `opened` jednou s prvním časem |
 * | platba zapsaná a stornovaná | `payment_recorded` a `payment_reversed`, bez částky |
 * | dobropis | `correction` s ID dobropisu |
 * | dva dobropisy | dva kroky `correction`, každý s vlastním ID |
 * | příběh samotného dobropisu | vystaveno, bez `correction` |
 * | zpráva po odeslání neprošla (selhala) | `sent` není |
 * | zpráva ještě čeká na odeslání | `sent` není |
 * | koncept | 404 |
 * | cizí firma | 404 |
 * | neexistující doklad | 404 |
 */

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    Queue::fake([RenderDocumentPdf::class, ScanFileObject::class]);
    Proposals::registerTestModules();
    InvoiceMessages::realOutbound();
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    ['token' => $this->token, 'company' => $this->companyId, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($this->companyId);
    $this->path = '/companies/{company}/documents/{document}/story';
    $this->get = fn (string $document, ?string $company = null, ?string $token = null): TestResponse => $this->withToken($token ?? $this->token)
        ->withHeader('Accept', 'application/json')->get('/api/companies/'.($company ?? $this->companyId)."/documents/{$document}/story");
    $this->kinds = fn (string $document): array => array_column(($this->get)($document)->assertOk()->json('steps'), 'kind');
    $this->render = function (): void {
        test()->artisan('events:work', ['--once' => true])->assertSuccessful();
        foreach (Queue::pushed(RenderDocumentPdf::class) as $job) {
            app()->call([$job, 'handle']);
        }
    };
    $this->tradesman = Actor::tradesman($this->companyId, $this->user->id);
});

it('vystaveno a odesláno SMS: dva kroky s časem a kanálem, v pořadí', function () {
    Outbound::at('2026-11-26 10:00');
    $draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $room = CreditNotes::room($this->company, $draft);
    $proposal = Proposals::approval($this->company, $room, ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($this->company, $draft)], text: null);

    CreditNotes::approveCard($this->company, $proposal);
    $before = ($this->get)($draft)->assertOk();
    Outbound::dispatch('2026-11-26 10:05');
    $response = ($this->get)($draft)->assertOk();

    $steps = $response->json('steps');
    expect(array_column($before->json('steps'), 'kind'))->toBe(['issued'])
        ->and(array_column($steps, 'kind'))->toBe(['issued', 'sent'])
        ->and([$steps[0]['channel'], $steps[0]['document_id']])->toBe([null, null])
        ->and([$steps[1]['channel'], $steps[1]['document_id']])->toBe(['sms', null])
        // Čas v pásmu firmy (Praha) a v pořadí: odeslání je po vystavení.
        ->and([$steps[0]['at'], $steps[1]['at']])->each->toMatch('/\+0[12]:00$/')
        ->and(CarbonImmutable::parse($steps[1]['at'])->getTimestamp())->toBeGreaterThanOrEqual(CarbonImmutable::parse($steps[0]['at'])->getTimestamp());
    ApiContract::matches($response, 'get', $this->path);
});

it('PDF vyrenderované: krok pdf_ready za vystavením', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    expect(($this->kinds)($id))->toBe(['issued']);

    ($this->render)();

    expect(($this->kinds)($id))->toBe(['issued', 'pdf_ready'])->and(app(FakeRenderer::class)->rendered)->not->toBe([]);
});

it('zákazník otevřel portál dvakrát: „otevřel“ jednou s prvním časem', function () {
    $invoice = CreditNotes::invoice($this->company);
    $link = app(PortalLinks::class)->open(portalStoryToken($this->company, $this->user->id, $invoice)) ?? throw new LogicException('Odkaz neplatí.');
    $actor = CompanyContext::run($this->companyId, fn () => app(PortalLinks::class)->actor($link));

    $first = CompanyActions::run($this->company, new RecordPortalOpening($link), actor: $actor);
    $second = CompanyActions::run($this->company, new RecordPortalOpening($link), actor: $actor);

    $steps = ($this->get)($invoice)->assertOk()->json('steps');
    $openedAt = CompanyContext::run($this->companyId, fn () => DB::table('domain_events')->where('type', 'document.opened')->where('aggregate_id', $invoice)->orderBy('seq')->value('occurred_at'));
    expect([$first->data['opened'], $second->data['opened']])->toBe([[$invoice], []])
        ->and(array_column($steps, 'kind'))->toBe(['issued', 'opened'])
        ->and(CarbonImmutable::parse($steps[1]['at'])->getTimestamp())->toBe(CarbonImmutable::parse((string) $openedAt)->getTimestamp());
});

it('zapsaná a stornovaná platba: oba kroky a v nich žádná částka', function () {
    $invoice = CreditNotes::invoice($this->company);
    $paid = CompanyActions::run($this->company, new RecordManualPayment($invoice, null, null), actor: $this->tradesman);
    expect($paid->ok())->toBeTrue((string) $paid->reason);
    $reversed = CompanyActions::run($this->company, new ReversePayment((string) $paid->data['payment_id']), actor: $this->tradesman);
    expect($reversed->ok())->toBeTrue((string) $reversed->reason);

    $response = ($this->get)($invoice)->assertOk();

    expect(array_column($response->json('steps'), 'kind'))->toBe(['issued', 'payment_recorded', 'payment_reversed'])
        ->and(json_encode($response->json()))->not->toContain('amount');
});

it('dobropis: krok s ID dobropisu', function () {
    $invoice = CreditNotes::invoice($this->company);
    $credit = CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);

    $steps = ($this->get)($invoice)->assertOk()->json('steps');

    expect(array_column($steps, 'kind'))->toBe(['issued', 'correction'])->and($steps[1]['document_id'])->toBe($credit->data['document_id']);
});

it('dva dobropisy: dva kroky correction, každý s vlastním ID', function () {
    $invoice = CreditNotes::invoice($this->company);
    $first = CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000);
    $second = CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000);
    expect($first->ok() && $second->ok())->toBeTrue((string) ($first->reason ?? $second->reason));

    $steps = ($this->get)($invoice)->assertOk()->json('steps');

    expect(array_column($steps, 'kind'))->toBe(['issued', 'correction', 'correction'])
        ->and(array_column(array_slice($steps, 1), 'document_id'))->toEqualCanonicalizing([$first->data['document_id'], $second->data['document_id']]);
});

it('příběh samotného dobropisu: vystaveno, bez kroku correction', function () {
    $invoice = CreditNotes::invoice($this->company);
    $credit = CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000);

    expect(($this->kinds)((string) $credit->data['document_id']))->toBe(['issued']);
});

it('zpráva, která po odeslání neprošla: krok sent není', function () {
    Outbound::at('2026-11-26 10:00');
    $draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $room = CreditNotes::room($this->company, $draft);
    $proposal = Proposals::approval($this->company, $room, ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($this->company, $draft)], text: null);
    CreditNotes::approveCard($this->company, $proposal);
    Outbound::dispatch('2026-11-26 10:05');
    expect(($this->kinds)($draft))->toBe(['issued', 'sent']);

    CompanyActions::run($this->company, new RunStatement("update room_messages set status = 'failed' where direction = 'outbound'"));

    expect(($this->kinds)($draft))->toBe(['issued']);
});

it('koncept, cizí firma a neexistující doklad jsou 404', function () {
    $draft = DocumentDrafts::create($this->company);
    $issued = DocumentDrafts::issuedWithLine($this->company);
    ['token' => $other, 'company' => $otherCompany] = CompanyDetailsApi::owner($this);

    $notFound = [
        ($this->get)($draft),
        ($this->get)((string) Str::uuid7()),
        ($this->get)($issued, $otherCompany),
        ($this->get)($issued, token: $other),
    ];

    foreach ($notFound as $response) {
        $response->assertNotFound();
        ApiContract::matches($response, 'get', $this->path);
    }
});

/** Token odkazu do portálu zakázky dokladu `$invoice` pro jejího zákazníka. */
function portalStoryToken(Company $company, string $userId, string $invoice): string
{
    $job = DocumentDrafts::load($company, $invoice)->job_id;

    return app(PortalLinks::class)->issue(Actor::tradesman($company->id, $userId), $job, CompanyContext::run($company->id, fn () => JobCustomer::of($job)));
}

<?php

use App\Domain\Actions\Actor;
use App\Domain\CustomerPortal\Messages\DerivedLinkTokens;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\Pdf\RenderHandoverPdf;
use App\Domain\HandoverProtocols\Signing\HandoverSignatureRetention;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\JobCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Předávací protokol v portálu (tabulka chování #1579): oddíl podepsaného protokolu zakázky odkazu se dnem podpisu,
 * prací, výhradami a PDF ke stažení za odkaz. Render PDF je fake (phpunit.xml) a běží jobem jako v
 * `HandoverProtocolPdfTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník otevře odkaz zakázky s podepsaným protokolem a hotovým PDF | oddíl protokolu, odkaz `?pdf=<ID protokolu>`, PDF jsou uložené bajty |
 * | protokol je podepsaný, PDF ještě není (render čeká nebo selhal) | oddíl s „PDF se připravuje“; `?pdf=` vrátí na stránku |
 * | nepodepsaný protokol | stránka ho neukáže; `?pdf=` vrátí na stránku |
 * | protokol jiné zakázky téhož zákazníka, jiné firmy, neexistující ID | stránka ho neukáže; `?pdf=` vrátí na stránku stejně jako PDF, které není |
 * | odkaz kontaktní osoby zakázky | protokol i PDF stejně jako zákazníkovi |
 * | odkaz na člověka bez zakázky | žádný protokol, ani jeho PDF |
 * | PDF faktury vedle protokolu | jde stáhnout dál stejným dotazem |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    $this->travelTo('2026-12-12 15:30:00');
    Queue::fake([ScanFileObject::class, RenderHandoverPdf::class, RenderDocumentPdf::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    ['company' => $companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
    $this->tradesman = Actor::tradesman($companyId, (string) $user->id);
    $this->customer = People::create($this->company, 'Jana Nováková', '+420602555111');
    $this->job = Jobs::create($this->company, $this->customer, 'Koupelna Nováková');
    // Protokol zakázky `$job`, s podpisem zákazníka prstem (`$signed`) a PDF (`$rendered`).
    $this->protocol = function (string $job, bool $signed = true, bool $rendered = true, ?string $reservations = 'Spára u vany se dodělá.'): string {
        $companyId = $this->company->id;
        $content = new HandoverContent('Obklad koupelny a nová baterie.', $reservations, []);
        $id = CompanyActions::string(CompanyActions::run($this->company, new DraftHandoverProtocol($job, $content), actor: $this->tradesman)->data['protocol_id'] ?? null, 'Protokol nevznikl.');
        if ($signed) {
            $signature = app(Files::class)->storeTrusted(Actor::system($companyId), FileFixtures::stream(FileFixtures::png('podpis')), 'job', $job, HandoverSignatureRetention::NAME);
            expect(CompanyActions::run($this->company, new SignHandoverProtocol($id, 1, $signature), actor: $this->tradesman)->ok())->toBeTrue();
        }
        if ($signed && $rendered) {
            app()->call([new RenderHandoverPdf($companyId, $id), 'handle']);
        }

        return $id;
    };
    $this->link = fn (string $job): string => app(PortalLinks::class)->issue($this->tradesman, $job, $this->customer);
    // `?pdf=` záznamu, který stránka neukazuje nebo jehož PDF není: zpět na stránku, z odpovědi nejde nic poznat.
    $this->noPdf = fn (string $token, string $id): TestResponse => $this->get("/p/{$token}?pdf={$id}")->assertStatus(303)->assertRedirect("/p/{$token}");
});

/** Odkazy „Stáhnout PDF“ na stránce, jak je vykreslila. */
function portalHandoverPdfLinks(TestResponse $page): array
{
    $html = new DOMDocument;
    @$html->loadHTML('<?xml encoding="utf-8"?>'.$page->content());

    return array_values(array_map(fn (DOMElement $a) => $a->getAttribute('href'), iterator_to_array((new DOMXPath($html))->query('//a[@download]') ?: [])));
}

it('zákazník otevře odkaz: oddíl podepsaného protokolu s dnem podpisu, prací, výhradami a PDF ke stažení', function () {
    $id = ($this->protocol)($this->job);
    $token = ($this->link)($this->job);

    $page = $this->get("/p/{$token}")->assertOk()
        ->assertSeeInOrder(['Předávací protokol', 'Podepsáno 12. prosince.', 'Obklad koupelny a nová baterie.', 'Výhrady: Spára u vany se dodělá.', 'Stáhnout PDF'])
        ->assertDontSee('PDF se připravuje')->assertDontSee($token, false);
    expect(portalHandoverPdfLinks($page))->toBe(["?pdf={$id}"]);

    $pdf = $this->get("/p/{$token}?pdf={$id}")->assertOk()->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
    $stored = CompanyContext::run($this->company->id, fn () => DB::table('handover_protocol_renders')->where('protocol_id', $id)->value('sha256'));
    expect(hash('sha256', $pdf->streamedContent()))->toBe($stored);
});

it('protokol bez výhrad je bez řádku výhrad a den podpisu je v pásmu firmy', function () {
    $this->travelTo('2026-12-12 23:30:00');
    ($this->protocol)($this->job, reservations: null);

    $this->get('/p/'.($this->link)($this->job))->assertOk()->assertSee('Podepsáno 13. prosince.')->assertDontSee('Výhrady');
});

it('podepsaný protokol bez hotového PDF: oddíl řekne, že se PDF připravuje, a PDF vrátí na stránku', function () {
    $id = ($this->protocol)($this->job, rendered: false);
    $token = ($this->link)($this->job);

    $page = $this->get("/p/{$token}")->assertOk()->assertSeeInOrder(['Předávací protokol', 'PDF se připravuje. Zkuste to prosím za chvíli.']);
    expect(portalHandoverPdfLinks($page))->toBe([]);
    ($this->noPdf)($token, $id);
});

it('nepodepsaný protokol stránka neukáže a jeho PDF nedá', function () {
    $id = ($this->protocol)($this->job, signed: false);
    $token = ($this->link)($this->job);

    $this->get("/p/{$token}")->assertOk()->assertDontSee('Předávací protokol')->assertDontSee('Obklad koupelny');
    ($this->noPdf)($token, $id);
});

it('protokol jiné zakázky téhož zákazníka, jiné firmy ani neexistující ID odkaz neukáže a PDF nedá', function () {
    $sameCustomer = ($this->protocol)(Jobs::create($this->company, $this->customer, 'Kuchyň Nováková'));
    $token = ($this->link)($this->job);
    ['company' => $strangerId, 'user' => $strangerUser] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($strangerId);
    $this->tradesman = Actor::tradesman($strangerId, (string) $strangerUser->id);
    $foreign = ($this->protocol)(Jobs::create($this->company, People::create($this->company, 'Petr Cizí', '+420602555999'), 'Cizí koupelna'));

    $this->get("/p/{$token}")->assertOk()->assertDontSee('Předávací protokol');
    foreach ([$sameCustomer, $foreign, '0193a0b4-0000-7000-8000-000000000000', 'ne-uuid'] as $id) {
        ($this->noPdf)($token, $id);
    }
});

it('odkaz kontaktní osoby zakázky ukáže protokol i jeho PDF stejně jako zákazníkovi', function () {
    $id = ($this->protocol)($this->job);
    $contact = People::create($this->company, 'Eva Nováková', '+420602555222');
    expect(Jobs::run($this->company, new AddJobContact($this->job, $contact))->ok())->toBeTrue();
    $token = app(PortalLinks::class)->issue($this->tradesman, $this->job, $contact);

    $page = $this->get("/p/{$token}")->assertOk()->assertSeeInOrder(['Předávací protokol', 'Obklad koupelny a nová baterie.']);
    expect(portalHandoverPdfLinks($page))->toBe(["?pdf={$id}"]);
    $this->get("/p/{$token}?pdf={$id}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

it('odkaz na člověka bez zakázky protokol neukáže ani nedá jeho PDF', function () {
    $id = ($this->protocol)($this->job);
    $link = app(PortalLinks::class)->issueLinked($this->tradesman, null, $this->customer, 'test:person-link');
    $token = DerivedLinkTokens::current($link);

    $this->get("/p/{$token}")->assertOk()->assertDontSee('Předávací protokol')->assertDontSee('Zakázka:');
    ($this->noPdf)($token, $id);
});

it('PDF faktury jde vedle protokolu stáhnout dál stejným dotazem', function () {
    $invoice = CreditNotes::invoice($this->company);
    $this->artisan('events:work', ['--once' => true])->assertSuccessful();
    foreach (Queue::pushed(RenderDocumentPdf::class) as $render) {
        app()->call([$render, 'handle']);
    }
    $job = CompanyContext::run($this->company->id, fn () => DB::table('documents')->where('id', $invoice)->value('job_id'));
    $this->customer = CompanyContext::run($this->company->id, fn () => JobCustomer::of($job));
    $protocol = ($this->protocol)($job);
    $token = ($this->link)($job);

    expect(portalHandoverPdfLinks($this->get("/p/{$token}")->assertOk()))->toBe(["?pdf={$invoice}", "?pdf={$protocol}"]);
    $this->get("/p/{$token}?pdf={$invoice}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get("/p/{$token}?pdf={$protocol}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
});

<?php

use App\Domain\Actions\Actor;
use App\Domain\CustomerPortal\Messages\DerivedLinkTokens;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Pdf\Fake\FakeRenderer;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Files\Retention\QuotePdfRetention;
use App\Domain\Quotes\Pdf\RenderQuotePdf;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * PDF nabídky v portálu (#2009, #1457 díl 3): tlačítko „Stáhnout PDF“ u nabídky stahuje uložené PDF té verze, kterou
 * zákazník na stránce vidí, stejnou cestou jako PDF dokladu (#278) a předávacího protokolu (#1579). Render běží jobem
 * jako v `QuotePdfStoreTest`, je fake (phpunit.xml).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | odeslaná verze má hotové PDF | u nabídky „Stáhnout PDF“ s odkazem `?pdf=<ID verze>`, PDF jsou uložené bajty, jméno `nabidka-<ID verze>.pdf` |
 * | PDF není (render čeká nebo selhal) | stránka je v pořádku bez tlačítka a bez textu o PDF; `?pdf=` vrátí na stránku (žádná 500); řemeslníkovi nic nepřišlo |
 * | odešla verze 2 | stránka ukazuje verzi 2: tlačítko až s jejím PDF, PDF verze 1 se nedá |
 * | nabídka jiné zakázky téhož zákazníka, jiné firmy, koncept, neexistující ID | stránka je neukáže; `?pdf=` vrátí na stránku stejně jako PDF, které není |
 * | odkaz na člověka bez zakázky | žádné PDF nabídky |
 * | výmaz dat zakázky | soubor třídy `quote` smí smazat; žádná zvláštní lhůta |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    $this->travelTo('2026-12-12 15:30:00');
    Queue::fake([ScanFileObject::class, RenderQuotePdf::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    $this->company = Companies::create('Hájek podlahy');
    $this->quote = Quotes::create($this->company);
    $this->job = Quotes::load($this->company, $this->quote)->job_id;
    $this->customer = Jobs::load($this->company, $this->job)->customer_person_id;
    $this->send = function (string $quote, int $version = 1) {
        expect(Quotes::run($this->company, SendQuote::direct($quote, $version))->ok())->toBeTrue();

        return Quotes::revision($this->company, $quote)->id;
    };
    $this->render = fn (string $revision) => app()->call([new RenderQuotePdf($this->company->id, $revision), 'handle']);
    $this->link = fn (): string => app(PortalLinks::class)->issue(Rules::tradesman($this->company), $this->job, $this->customer);
    // `?pdf=` záznamu, který stránka neukazuje nebo jehož PDF není: zpět na stránku, z odpovědi nejde nic poznat.
    $this->noPdf = fn (string $token, string $id): TestResponse => $this->get("/p/{$token}?pdf={$id}")->assertStatus(303)->assertRedirect("/p/{$token}");
});

/** Odkazy „Stáhnout PDF“ na stránce, jak je vykreslila. */
function portalQuotePdfLinks(TestResponse $page): array
{
    $html = new DOMDocument;
    @$html->loadHTML('<?xml encoding="utf-8"?>'.$page->content());

    return array_values(array_map(fn (DOMElement $a) => $a->getAttribute('href'), iterator_to_array((new DOMXPath($html))->query('//a[@download]') ?: [])));
}

it('odeslaná verze s hotovým PDF: u nabídky je „Stáhnout PDF“ a odkaz dá uložené PDF', function () {
    $revision = ($this->send)($this->quote);
    ($this->render)($revision);
    $token = ($this->link)();

    $page = $this->get("/p/{$token}")->assertOk()->assertSee('Stáhnout PDF')->assertDontSee('PDF se připravuje')->assertDontSee($token, false);
    expect(portalQuotePdfLinks($page))->toBe(["?pdf={$revision}"]);

    $pdf = $this->get("/p/{$token}?pdf={$revision}")->assertOk()->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer');
    $stored = CompanyContext::run($this->company->id, fn () => DB::table('quote_renders')->where('revision_id', $revision)->value('sha256'));
    expect(hash('sha256', $pdf->streamedContent()))->toBe($stored)
        ->and($pdf->headers->get('Content-Disposition'))->toBe("inline; filename=nabidka-{$revision}.pdf");
});

it('PDF není, protože render čeká nebo selhal: stránka bez tlačítka, žádná 500 a řemeslníkovi nic nepřijde', function () {
    $revision = ($this->send)($this->quote);
    $token = ($this->link)();

    $page = $this->get("/p/{$token}")->assertOk()->assertDontSee('Stáhnout PDF')->assertDontSee('PDF se připravuje');
    expect(portalQuotePdfLinks($page))->toBe([]);
    ($this->noPdf)($token, $revision);

    app(FakeRenderer::class)->fails = true;
    $job = new RenderQuotePdf($this->company->id, $revision);
    Log::spy();
    expect(fn () => app()->call([$job, 'handle']))->toThrow(RenderFailed::class);
    $job->failed(new RenderFailed('Render PDF selhal (fake).'));

    expect(portalQuotePdfLinks($this->get("/p/{$token}")->assertOk()->assertDontSee('Stáhnout PDF')))->toBe([])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('proposals')->count()))->toBe(0);
    ($this->noPdf)($token, $revision);
});

it('odešla verze 2: stránka ukazuje verzi 2, tlačítko je až s jejím PDF a PDF verze 1 se nedá', function () {
    $first = ($this->send)($this->quote);
    ($this->render)($first);
    expect(CompanyActions::run($this->company, new EditQuote($this->quote, 2, Quotes::content('Pokládka dlažby')))->ok())->toBeTrue();
    $second = ($this->send)($this->quote, 3);
    $token = ($this->link)();

    expect(portalQuotePdfLinks($this->get("/p/{$token}")->assertOk()->assertSee('Pokládka dlažby', false)))->toBe([]);
    ($this->noPdf)($token, $first);
    ($this->noPdf)($token, $second);

    ($this->render)($second);

    expect(portalQuotePdfLinks($this->get("/p/{$token}")->assertOk()))->toBe(["?pdf={$second}"]);
    $this->get("/p/{$token}?pdf={$second}")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    ($this->noPdf)($token, $first);
});

it('nabídka jiné zakázky téhož zákazníka, jiné firmy, koncept ani neexistující ID: stránka je neukáže a PDF nedá', function () {
    $other = Jobs::create($this->company, $this->customer, 'Kuchyň Novák');
    $otherQuote = CompanyActions::run($this->company, new CreateQuote($other, Quotes::content('Kuchyňská linka')))->data['quote_id'];
    $sameCustomer = ($this->send)($otherQuote);
    ($this->render)($sameCustomer);
    $firstRevision = ($this->send)($this->quote);
    ($this->render)($firstRevision);
    expect(CompanyActions::run($this->company, new EditQuote($this->quote, 2, Quotes::content('Pokládka dlažby')))->ok())->toBeTrue();
    $draft = Quotes::revision($this->company, $this->quote)->id;
    expect($draft)->not->toBe($firstRevision);
    $token = ($this->link)();

    $stranger = Companies::create('Cizí podlahy');
    $foreignQuote = Quotes::create($stranger, '777000999');
    expect(Quotes::run($stranger, SendQuote::direct($foreignQuote, 1))->ok())->toBeTrue();
    $foreign = Quotes::revision($stranger, $foreignQuote)->id;
    app()->call([new RenderQuotePdf($stranger->id, $foreign), 'handle']);

    expect(portalQuotePdfLinks($this->get("/p/{$token}")->assertOk()->assertDontSee('Kuchyňská linka')))->toBe(["?pdf={$firstRevision}"]);
    // Jen PDF verze, kterou stránka ukazuje (1), se dá; rozpracovaný koncept nad ní ne.
    foreach ([$sameCustomer, $foreign, $draft, '0193a0b4-0000-7000-8000-000000000000', 'ne-uuid'] as $id) {
        ($this->noPdf)($token, $id);
    }
});

it('odkaz na člověka bez zakázky PDF nabídky neukáže ani nedá', function () {
    $revision = ($this->send)($this->quote);
    ($this->render)($revision);
    $link = app(PortalLinks::class)->issueLinked(Rules::tradesman($this->company), null, $this->customer, 'test:person-link');
    $token = DerivedLinkTokens::current($link);

    expect(portalQuotePdfLinks($this->get("/p/{$token}")->assertOk()))->toBe([]);
    ($this->noPdf)($token, $revision);
});

it('výmaz dat zakázky: soubor třídy quote bez renderu jde smazat, soubor s renderem Files::delete srozumitelně odmítne', function () {
    $company = $this->company->id;
    $files = app(Files::class);
    $file = $files->storeTrusted(Actor::system($company), FileFixtures::stream('%PDF-nabídka'), 'job', $this->job, QuotePdfRetention::NAME);

    $files->delete(Actor::system($company), $file);

    expect(CompanyContext::run($company, fn () => DB::table('files')->where('id', $file)->exists()))->toBeFalse();

    // Skutečný render: řádek `quote_renders` drží soubor; výmaz zákazníka smaže napřed řádek (`ErasePersonQuotePdfTest`).
    ($this->render)(($this->send)($this->quote));
    $rendered = CompanyContext::run($company, fn () => DB::table('quote_renders')->value('file_id'));

    expect(fn () => $files->delete(Actor::system($company), $rendered))->toThrow(FileRejected::class)
        ->and(CompanyContext::run($company, fn () => DB::table('files')->where('id', $rendered)->exists()))->toBeTrue();
});

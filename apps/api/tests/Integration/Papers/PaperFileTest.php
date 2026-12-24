<?php

use App\Domain\Actions\Actor;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\DiscardPaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Formats\Word\WordFormat;
use App\Domain\Papers\Pdf\RenderedPaperPdf;
use App\Domain\Papers\Pdf\RenderPaperPdf;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Stažení dokumentu jako Word (#2287): `PUT` ho vyžádá, `GET` na stejné adrese stáhne. Word vzniká skutečným pandocem,
 * jeho obsah zkouší `PaperWordTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | nikdo o Word neřekl | 404, nic se nepřipravuje |
 * | vyžádání | jedna příprava, i když přijde dvakrát; hotový jde stáhnout a znovu se nepřipravuje |
 * | vyžádání v noční údržbě | příprava počká na její konec a další žádost druhou nepošle |
 * | úprava dokumentu | starý Word se nevydá, nový se musí vyžádat |
 * | Word nevznikl | jedno oznámení, čtení to řekne; nové vyžádání ho zkusí znovu a další selhání oznámí znovu |
 * | zahozený dokument | „už tu není“, nic se nepřipravuje |
 * | cizí a neznámý dokument, neznámý formát, PDF | 404, nic se nepřipravuje |
 */

uses(CleanDatabase::class);

const PAPER_FILE_PATH = '/companies/{company}/papers/{paper}/files/{format}';

beforeEach(function () {
    FileFixtures::bindRetention();
    $this->travelTo('2026-12-12 15:30:00');
    Queue::fake([ScanFileObject::class, RenderPaperPdf::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    ['token' => $this->token, 'company' => $companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
    $this->tradesman = Actor::tradesman($companyId, (string) $user->id);
    $job = Jobs::create($this->company, People::create($this->company, 'Jana Nováková', '+420602555111'), 'Koupelna');
    $this->paper = CompanyActions::string(CompanyActions::run($this->company, new CreatePaper($job, null, 'Záruční list',
        [['type' => 'paragraph', 'slots' => ['text' => 'Záruka 24 měsíců.']]], []), actor: $this->tradesman)->data['paper_id'] ?? null, 'Dokument nevznikl.');
    $this->call = fn (string $method, ?string $paper = null, string $format = 'docx', ?string $company = null, ?string $token = null): TestResponse => $this->withToken($token ?? $this->token)
        ->json($method, '/api/companies/'.($company ?? $companyId).'/papers/'.($paper ?? $this->paper)."/files/{$format}");
    /** Přípravy souborů ve frontě od začátku testu. */
    $this->jobs = fn (): array => Queue::pushed(RenderPaperPdf::class)->values()->all();
    $this->notices = fn (): array => CompanyContext::run($companyId, fn () => DB::table('proposals')->pluck('payload')
        ->map(fn (string $payload) => json_decode($payload, true)['text'])->all());
});

it('Word vznikne, až když si o něj řemeslník řekne, a jen jednou; pak jde stáhnout', function () {
    ApiContract::matches(($this->call)('GET')->assertNotFound(), 'get', PAPER_FILE_PATH);
    expect(($this->jobs)())->toBe([]);

    ApiContract::matches(($this->call)('PUT')->assertNoContent(), 'put', PAPER_FILE_PATH);
    ($this->call)('PUT')->assertNoContent();
    ($this->call)('GET')->assertNotFound();

    $jobs = ($this->jobs)();
    expect(array_map(fn (RenderPaperPdf $job) => [$job->companyId, $job->paperId, $job->number, $job->format], $jobs))->toBe([[$this->company->id, $this->paper, 1, 'docx']]);
    app()->call([$jobs[0], 'handle']);

    $response = ($this->call)('GET')->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document')
        ->assertHeader('Content-Disposition', "inline; filename=dokument-{$this->paper}.docx");
    expect($response->streamedContent())->toStartWith('PK');
    // Hotový Word se znovu nepřipravuje, ani když už značka běžícího pokusu vypršela.
    $this->travel(1)->hours();
    ($this->call)('PUT')->assertNoContent();
    expect(($this->jobs)())->toHaveCount(1);
});

it('po úpravě dokumentu se starý Word nevydá a nový vznikne až na další žádost', function () {
    ($this->call)('PUT')->assertNoContent();
    app()->call([($this->jobs)()[0], 'handle']);
    expect(CompanyActions::run($this->company, new EditPaper($this->paper, 1, title: 'Záruka'), actor: $this->tradesman)->ok())->toBeTrue();

    ($this->call)('GET')->assertNotFound();
    ($this->call)('PUT')->assertNoContent();

    expect(array_map(fn (RenderPaperPdf $job) => $job->number, ($this->jobs)()))->toBe([1, 2]);
});

it('nepovedený Word oznámí a při čtení to řekne; na novou žádost ho zkusí znovu a další selhání oznámí znovu', function () {
    $boom = new RenderFailed('Pandoc Word nevytvořil.');
    ($this->call)('PUT')->assertNoContent();
    ($this->jobs)()[0]->failed($boom);
    ($this->jobs)()[0]->failed($boom);

    $failed = ($this->call)('GET')->assertStatus(422)->assertJson(['code' => RenderedPaperPdf::failedCode('docx'), 'message' => WordFormat::NOTICE]);
    ApiContract::matches($failed, 'get', PAPER_FILE_PATH);
    expect(($this->notices)())->toBe([WordFormat::NOTICE]);

    ($this->call)('PUT')->assertNoContent();
    expect(($this->jobs)())->toHaveCount(2);
    // Nový pokus běží: čtení neříká, že se to nepovedlo.
    ($this->call)('GET')->assertNotFound();
    ($this->jobs)()[1]->failed($boom);

    ($this->call)('GET')->assertStatus(422);
    expect(($this->notices)())->toBe([WordFormat::NOTICE, WordFormat::NOTICE]);
});

it('když příprava zmizí bez selhání, jde o Word po čase požádat znovu', function () {
    ($this->call)('PUT')->assertNoContent();
    $this->travel(16)->minutes();
    ($this->call)('PUT')->assertNoContent();

    expect(($this->jobs)())->toHaveCount(2);
});

it('příprava, která čeká na konec noční údržby, zůstane jediná', function () {
    $timezone = config()->string('app.timezone');
    config(['files.maintenance.enabled' => true, 'files.maintenance.start' => now($timezone)->format('H:i'), 'files.maintenance.minutes' => 30, 'files.maintenance.timezone' => $timezone]);
    ($this->call)('PUT')->assertNoContent();
    app()->call([($this->jobs)()[0], 'handle']);

    // Uprostřed údržby a krátce po ní, kdy odložená příprava teprve přijde na řadu.
    foreach ([20, 16] as $minutes) {
        $this->travel($minutes)->minutes();
        ($this->call)('PUT')->assertNoContent();
        ($this->call)('GET')->assertNotFound();
    }
    expect(($this->jobs)())->toHaveCount(1);

    app()->call([($this->jobs)()[0], 'handle']);
    ($this->call)('GET')->assertOk();
});

it('zahozený dokument řekne, že už tu není; cizí, neznámý dokument i formát jsou 404 a nic se nepřipravuje', function () {
    ['token' => $stranger, 'company' => $other] = CompanyDetailsApi::owner($this);
    foreach (['GET', 'PUT'] as $method) {
        ($this->call)($method, token: $stranger)->assertNotFound();
        ApiContract::matches(($this->call)($method, company: $other, token: $stranger)->assertNotFound(), $method, PAPER_FILE_PATH);
        ($this->call)($method, '0193a0b4-0000-7000-8000-000000000000')->assertNotFound();
        foreach (['odt', 'pdf'] as $format) {
            ($this->call)($method, format: $format)->assertNotFound();
        }
    }
    expect(CompanyActions::run($this->company, new DiscardPaper($this->paper, 1), actor: $this->tradesman)->ok())->toBeTrue();
    foreach (['GET', 'PUT'] as $method) {
        $gone = ($this->call)($method)->assertStatus(422)->assertJson(['code' => RenderedPaperPdf::GONE]);
        ApiContract::matches($gone, $method, PAPER_FILE_PATH);
    }

    expect(($this->jobs)())->toBe([]);
});

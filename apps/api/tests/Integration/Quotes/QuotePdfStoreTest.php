<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Documents\Pdf\Fake\FakeRenderer;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\RecordQuoteRender;
use App\Domain\Quotes\Actions\RecordQuoteRenderFailure;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Pdf\RenderQuotePdf;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Quotes;

/*
 * Uložení PDF odeslané verze nabídky (#2008, #1457 díl 2) stejným mechanismem jako doklady (#1452) a předávací
 * protokoly (#1952): konzument události `quote.sent`, job renderu, společný krok `StoreRenderedPdf`, záznam renderu
 * akcí. Render je fake (phpunit.xml), šablonu a obsah tisku testuje `QuotePdfTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | verze odešla | odeslání proběhne hned bez renderu; konzument pošle do fronty jeden render |
 * | render proběhne | soubor zakázky třídy `quote`, řádek renderu a událost bez obsahu; zdroj je snímek verze s časem odeslání |
 * | opakovaný job | nic se nezdvojí |
 * | firma po renderu změní údaje | druhý job nic nerenderuje, uložené PDF zůstává |
 * | nabídka se upraví a odešle jako verze 2 | verze 1 si PDF drží, verze 2 má vlastní |
 * | název zakázky se změní po odeslání, před renderem | PDF nese stav při renderu; po renderu se už nemění |
 * | koncept | PDF nevzniká; akce i databáze zápis renderu odmítnou |
 * | render zapíše | jen systém a jen soubor zakázky nabídky se sedícím otiskem |
 * | detail nabídky v šuplíku | každá verze s hotovým PDF nese jeho ID, ostatní `null` |
 * | render selže, pokusy došly | log a jedna událost na verzi; nabídka zůstává odeslaná, nic se neoznamuje; hotový render nedostane nic |
 * | řádek renderu | nejde změnit; smazat jde, jen dokud zákazník verzi nepřijal (výmaz člověka, `ErasePersonQuotePdfTest`); cizí firma ho nevidí |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    $this->travelTo('2026-12-12 15:30:00');
    Queue::fake([ScanFileObject::class, RenderQuotePdf::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    $this->company = Companies::create('Hájek podlahy');
    $this->fake = app(FakeRenderer::class);
    $this->quote = Quotes::create($this->company);
    $this->send = function (int $version = 1): string {
        expect(Quotes::run($this->company, SendQuote::direct($this->quote, $version))->ok())->toBeTrue();

        return Quotes::revision($this->company, $this->quote)->id;
    };
    $this->render = fn (string $revision) => app()->call([new RenderQuotePdf($this->company->id, $revision), 'handle']);
    $this->state = fn () => CompanyContext::run($this->company->id, fn () => [
        'renders' => DB::table('quote_renders')->get()->map(fn ($row) => (array) $row)->all(),
        'pdfs' => DB::table('files')->where('retention_class', 'quote')->get(['id', 'subject_type', 'subject_id'])->map(fn ($row) => (array) $row)->all(),
        'events' => DB::table('domain_events')->where('type', 'like', 'quote.pdf%')->get(['type', 'aggregate_id', 'payload'])
            ->map(fn ($row) => [$row->type, $row->aggregate_id, json_decode($row->payload, true)])->all(),
        'notices' => DB::table('proposals')->count(),
    ]);
    $this->jobId = fn (): string => Quotes::load($this->company, $this->quote)->job_id;
});

it('verze odešla: odeslání proběhne hned bez renderu a konzument pošle do fronty jeden render', function () {
    $revision = ($this->send)();

    expect(Quotes::load($this->company, $this->quote)->state)->toBe(Quote::SENT)->and(($this->state)()['renders'])->toBe([])
        ->and($this->fake->rendered)->toBe([]);
    $this->artisan('events:work', ['--once' => true])->assertSuccessful();
    $pushed = Queue::pushed(RenderQuotePdf::class);

    expect($pushed)->toHaveCount(1)->and($pushed[0]->revisionId)->toBe($revision)->and($pushed[0]->companyId)->toBe($this->company->id);
});

it('render: soubor zakázky třídy quote, řádek renderu a událost bez obsahu; zdroj je snímek verze s časem odeslání', function () {
    $revision = ($this->send)();

    ($this->render)($revision);

    $state = ($this->state)();
    $source = $this->fake->rendered[0];
    expect($this->fake->rendered)->toHaveCount(1)
        ->and($source->template)->toBe(resource_path('typst/quote'))
        ->and($source->createdAt->format(DATE_ATOM))->toBe('2026-12-12T15:30:00+00:00')
        ->and($state['renders'])->toHaveCount(1)
        ->and($state['renders'][0])->toMatchArray(['revision_id' => $revision, 'renderer_version' => 'fake', 'template_version' => $source->templateVersion()])
        ->and($state['pdfs'])->toBe([['id' => $state['renders'][0]['file_id'], 'subject_type' => 'job', 'subject_id' => ($this->jobId)()]])
        ->and($state['events'])->toEqual([['quote.pdf_rendered', $this->quote, [
            'job_id' => ($this->jobId)(), 'revision_id' => $revision, 'file_id' => $state['renders'][0]['file_id'], 'render_id' => $state['renders'][0]['id'],
        ]]]);
});

it('opakovaný job nic nezdvojí a po změně firmy se uložené PDF neobnovuje z živých dat', function () {
    $revision = ($this->send)();
    ($this->render)($revision);
    $first = ($this->state)();

    CompanyActions::run($this->company, new RunStatement("update companies set name = 'Přejmenováno' where id = ?", [$this->company->id]));
    ($this->render)($revision);

    expect(($this->state)())->toBe($first)->and($this->fake->rendered)->toHaveCount(1);
});

it('strany a název zakázky se čtou při renderu: změna před renderem je v PDF, po renderu se už nic nemění', function () {
    $revision = ($this->send)();
    CompanyActions::run($this->company, new RunStatement("update jobs set title = 'Přejmenovaná zakázka' where id = ?", [($this->jobId)()]));

    ($this->render)($revision);
    CompanyActions::run($this->company, new RunStatement("update jobs set title = 'Podruhé přejmenovaná' where id = ?", [($this->jobId)()]));
    ($this->render)($revision);

    expect($this->fake->rendered)->toHaveCount(1)->and($this->fake->rendered[0]->data['job'])->toBe('Přejmenovaná zakázka');
});

it('nová verze nabídky má vlastní PDF a verze 1 si své drží', function () {
    $first = ($this->send)();
    ($this->render)($first);
    expect(CompanyActions::run($this->company, new EditQuote($this->quote, 2, Quotes::content('Pokládka dlažby')))->ok())->toBeTrue();
    $second = ($this->send)(3);

    ($this->render)($second);

    $state = ($this->state)();
    expect($first)->not->toBe($second)->and(array_column($state['renders'], 'revision_id'))->toEqualCanonicalizing([$first, $second])
        ->and($state['pdfs'])->toHaveCount(2)->and($state['events'])->toHaveCount(2);
});

it('koncept PDF nemá: job nic nevyrenderuje, akce i databáze zápis renderu odmítnou', function () {
    $draft = Quotes::revision($this->company, $this->quote)->id;
    $file = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream('%PDF-ruční'), 'job', ($this->jobId)(), 'communication');

    ($this->render)($draft);
    $result = app(Actions::class)->run(Actor::system($this->company->id), new RecordQuoteRender($draft, $file, hash('sha256', '%PDF-ruční'), str_repeat('a', 64), 'fake'));

    expect($this->fake->rendered)->toBe([])->and(($this->state)()['renders'])->toBe([])->and(($this->state)()['events'])->toBe([])
        ->and($result->ok())->toBeFalse()->and($result->rejectionCode(''))->toBe(RecordQuoteRender::NOT_SENT)
        ->and(fn () => CompanyActions::run($this->company, new RunStatement(
            "insert into quote_renders (id, company_id, revision_id, file_id, sha256, template_version, renderer_version, rendered_at) values (gen_random_uuid(), ?, ?, ?, ?, ?, 'fake', now())",
            [$this->company->id, $draft, $file, hash('sha256', '%PDF-ruční'), str_repeat('a', 64)],
        )))->toThrow(QueryException::class, 'quote_render_needs_sent_revision');
});

it('render zapíše jen systém a jen soubor zakázky nabídky se sedícím otiskem', function () {
    $revision = ($this->send)();
    $file = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream('%PDF-ruční'), 'job', ($this->jobId)(), 'communication');
    $actor = Actor::tradesman($this->company->id, (string) Str::uuid7());
    $record = fn (string $sha, ?Actor $by = null, string $template = 'a') => app(Actions::class)
        ->run($by ?? Actor::system($this->company->id), new RecordQuoteRender($revision, $file, $sha, str_repeat($template, 64), 'fake'));

    expect($record(hash('sha256', '%PDF-jiné'))->rejectionCode(''))->toBe('render_file_mismatch')
        ->and($record(hash('sha256', '%PDF-ruční'), $actor)->rejectionCode(''))->toBe('system_required')
        ->and(($this->state)()['renders'])->toBe([]);

    // Druhý zápis (jiná verze šablony mezi pokusy) vrátí první řádek a událost nezdvojí.
    $first = $record(hash('sha256', '%PDF-ruční'))->data;
    expect($record(hash('sha256', '%PDF-ruční'), template: 'b')->data)->toBe($first)
        ->and(($this->state)()['renders'])->toHaveCount(1)->and(($this->state)()['events'])->toHaveCount(1);
});

it('pokusy došly: log a jedna událost na verzi, nabídka zůstává odeslaná a řemeslník dostane jedno oznámení (#2539); hotový render nedostane nic', function () {
    $revision = ($this->send)();
    $this->fake->fails = true;
    $job = new RenderQuotePdf($this->company->id, $revision);
    Log::spy();

    expect(fn () => app()->call([$job, 'handle']))->toThrow(RenderFailed::class);
    $job->failed(new RenderFailed('Render PDF selhal (fake).'));
    $job->failed(new RenderFailed('Render PDF selhal (fake).'));

    expect(($this->state)()['events'])->toEqual([['quote.pdf_render_failed', $this->quote, ['job_id' => ($this->jobId)(), 'revision_id' => $revision, 'attempts' => 1, 'exception' => 'render_failed']]])
        ->and(($this->state)()['notices'])->toBe(1)->and(Quotes::load($this->company, $this->quote)->state)->toBe(Quote::SENT);
    Log::shouldHaveReceived('error')->with('PDF odeslané verze nabídky nevzniklo ani po všech pokusech.', [
        'company_id' => $this->company->id, 'revision_id' => $revision, 'attempts' => 1, 'exception' => RenderFailed::class,
    ])->twice();

    $this->fake->fails = false;
    ($this->render)($revision);
    $job->failed(null);
    $after = app(Actions::class)->run(Actor::system($this->company->id), new RecordQuoteRenderFailure($revision, 3, 'render_failed'));
    expect(($this->state)()['events'])->toHaveCount(2)->and($after->data['job_id'])->toBeNull();
});

it('řádek renderu nejde změnit, řádek přijaté verze ani smazat a cizí firma ho nevidí', function () {
    ($this->render)(($this->send)());
    Quotes::setState($this->company, $this->quote, Quote::ACCEPTED);
    $other = Companies::create('Cizí');

    foreach (["update quote_renders set renderer_version = 'x'", 'delete from quote_renders'] as $statement) {
        expect(fn () => CompanyActions::run($this->company, new RunStatement($statement, [])))->toThrow(QueryException::class, 'quote_render_is_immutable');
    }
    expect(CompanyContext::run($other->id, fn () => DB::table('quote_renders')->count()))->toBe(0);
});

it('šuplík nabídne jen hotové PDF zobrazené verze a jiná firma ho nestáhne', function () {
    ['token' => $token, 'company' => $other, 'user' => $user] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->company, $user);
    $revision = ($this->send)();
    $get = fn (string $company) => $this->withToken($token)->getJson("/api/companies/{$company}/quote-revisions/{$revision}/pdf");
    $row = fn () => $this->withToken($token)->getJson("/api/companies/{$this->company->id}/drawer/records?kind=quotes")->assertOk()->json('items.0.document');

    $get($this->company->id)->assertNotFound();
    expect($row())->not->toHaveKey('pdf_revision_id');
    ($this->render)($revision);
    expect($row())->toMatchArray(['revision_no' => 1, 'pdf_revision_id' => $revision]);
    $detail = fn () => $this->withToken($token)->getJson("/api/companies/{$this->company->id}/drawer/records/quotes/{$this->quote}")->assertOk()->json('revisions');
    expect(array_column($detail(), 'pdf_revision_id'))->toBe([$revision]);
    $response = $get($this->company->id)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(hash('sha256', $response->streamedContent()))->toBe(($this->state)()['renders'][0]['sha256']);
    $get($other)->assertNotFound();
    expect(CompanyActions::run($this->company, new EditQuote($this->quote, 2, Quotes::content('Vinyl')))->ok())->toBeTrue();
    expect($row()['pdf_revision_id'])->toBe($revision);
    ($this->send)(3);
    expect($row()['revision_no'])->toBe(2)->and($row())->not->toHaveKey('pdf_revision_id');
    // Detail nabídky: starší verze si PDF drží, nová bez renderu ho ještě nemá.
    expect(array_column($detail(), 'pdf_revision_id'))->toBe([$revision, null]);
});

<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Documents\Actions\RecordDocumentRender;
use App\Domain\Documents\Document;
use App\Domain\Documents\Pdf\Fake\FakeRenderer;
use App\Domain\Documents\Pdf\PdfRenderer;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Documents\Pdf\Typst\TypstRenderer;
use App\Domain\Documents\Printing\DocumentPdf;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Files\Files;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Files\FileFixtures;

uses(CleanDatabase::class);

/*
 * Render PDF vystaveného dokladu po vystavení a jeho neměnné uložení (tabulka testů #1452). Render je fake
 * (phpunit.xml); skutečný Typst ověřuje `Pdf/TypstRendererTest` a sestavení dokladu `DocumentPdfTest`.
 */

beforeEach(function () {
    Queue::fake([RenderDocumentPdf::class]);
    [$this->company, $this->other] = Companies::two();
    $user = Companies::user();
    Companies::addMember($this->company, $user);
    $this->reader = Actor::tradesman($this->company->id, $user->id);
    $this->fake = app(FakeRenderer::class);
    // Joby renderu, které konzumenti `document.issued` poslali od posledního volání.
    $this->pushed = function (): array {
        $before = count(Queue::pushed(RenderDocumentPdf::class));
        test()->artisan('events:work', ['--once' => true])->assertSuccessful();

        return array_slice(Queue::pushed(RenderDocumentPdf::class)->all(), $before);
    };
    $this->handle = fn (RenderDocumentPdf $job) => app()->call([$job, 'handle']);
    $this->state = fn (?string $companyId = null) => CompanyContext::run($companyId ?? $this->company->id, fn () => [
        'renders' => DB::table('document_renders')->get()->map(fn ($row) => (array) $row)->all(),
        'files' => DB::table('files')->get(['id', 'subject_type', 'subject_id', 'retention_class'])->map(fn ($row) => (array) $row)->all(),
        'events' => DB::table('domain_events')->where('type', 'document.pdf_rendered')->get(['aggregate_id', 'payload'])
            ->map(fn ($row) => ['aggregate_id' => $row->aggregate_id, 'payload' => json_decode($row->payload, true)])->all(),
    ]);
    $this->maintenance = fn () => config(['files.maintenance.enabled' => true, 'files.maintenance.start' => '01:00', 'files.maintenance.minutes' => 30, 'files.maintenance.timezone' => 'Europe/Prague']);
});

it('vystavení dokladu: právě jeden render a jeden soubor, který patří dokladu', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    $jobs = ($this->pushed)();
    expect($jobs)->toHaveCount(1)->and($jobs[0]->companyId)->toBe($this->company->id)->and($jobs[0]->documentId)->toBe($id)
        ->and($jobs[0]->queue)->toBeNull();

    ($this->handle)($jobs[0]);

    $document = DocumentDrafts::load($this->company, $id);
    $state = ($this->state)();
    expect($state['renders'])->toHaveCount(1)
        ->and($state['files'])->toBe([['id' => $state['renders'][0]['file_id'], 'subject_type' => 'document', 'subject_id' => $id, 'retention_class' => 'document']])
        ->and($state['events'])->toEqual([['aggregate_id' => $id, 'payload' => [
            'job_id' => $document->job_id, 'doc_type' => $document->doc_type, 'file_id' => $state['renders'][0]['file_id'], 'render_id' => $state['renders'][0]['id'],
        ]]])
        ->and($this->fake->rendered)->toHaveCount(1);
});

it('otisk v document_renders sedí se souborem a s tím, čím PDF vzniklo', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    ($this->handle)(($this->pushed)()[0]);

    $render = ($this->state)()['renders'][0];
    $pdf = FileFixtures::contents(app(Files::class)->read($this->reader, $render['file_id']));
    $template = CompanyContext::run($this->company->id, fn () => DocumentPdf::source(DocumentDrafts::load($this->company, $id))->templateVersion());
    expect($pdf)->toStartWith('%PDF-')->toBe($this->fake->render($this->fake->rendered[0]))
        ->and($render['sha256'])->toBe(hash('sha256', $pdf))
        ->and($render['template_version'])->toBe($template)->toMatch('/^[0-9a-f]{64}$/')
        ->and($render['renderer_version'])->toBe('fake')
        ->and($render['document_id'])->toBe($id);
});

it('opakovaný job a znovu přehraný konzument nic nezdvojí', function () {
    DocumentDrafts::issuedWithLine($this->company);
    $job = ($this->pushed)()[0];
    ($this->handle)($job);
    $first = ($this->state)();

    ($this->handle)($job);
    DB::connection(Connections::OWNER)->table('event_consumers')->where('name', 'documents.render_issued')->delete();
    $replayed = ($this->pushed)();
    expect($replayed)->toHaveCount(1);
    ($this->handle)($replayed[0]);

    expect(($this->state)())->toBe($first)->and($this->fake->rendered)->toHaveCount(1);
});

it('souběžné joby: druhý zápis renderu vrátí první a událost nezdvojí', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    ($this->handle)(($this->pushed)()[0]);
    $first = ($this->state)();
    $render = $first['renders'][0];

    // Druhý job prošel kontrolou dřív, než první zapsal řádek: soubor dostal stejný (Files ho odbaví podle obsahu).
    $result = app(Actions::class)->run(Actor::system($this->company->id), new RecordDocumentRender($id, $render['file_id'], $render['sha256'], $render['template_version'], 'jiná verze'));

    expect($result->ok())->toBeTrue()->and($result->data)->toEqual(['document_id' => $id, 'render_id' => $render['id'], 'file_id' => $render['file_id']])
        ->and(($this->state)())->toBe($first);
});

it('koncept se nerenderuje', function () {
    $draft = DocumentDrafts::create($this->company);
    expect(($this->pushed)())->toBe([]);

    ($this->handle)(new RenderDocumentPdf($this->company->id, $draft));
    $result = app(Actions::class)->run(Actor::system($this->company->id), new RecordDocumentRender($draft, (string) Str::uuid(), str_repeat('a', 64), str_repeat('b', 64), 'fake'));

    expect($result->rejectionCode('ok'))->toBe('document_not_issued')
        ->and(($this->state)())->toBe(['renders' => [], 'files' => [], 'events' => []])
        ->and($this->fake->rendered)->toBe([]);
});

it('změnu ani smazání řádku renderu databáze odmítne', function (string $statement) {
    DocumentDrafts::issuedWithLine($this->company);
    ($this->handle)(($this->pushed)()[0]);

    expect(fn () => DB::connection(Connections::OWNER)->statement($statement))->toThrow(QueryException::class, 'document_render_is_immutable');
    expect(($this->state)()['renders'])->toHaveCount(1);
})->with([
    'změna' => ["update document_renders set renderer_version = 'jiná'"],
    'smazání' => ['delete from document_renders'],
]);

it('v okně údržby antiviru se job vrátí do fronty a po něm doběhne', function () {
    ($this->maintenance)();
    $this->travelTo(now('Europe/Prague')->setTime(12, 0));
    DocumentDrafts::issuedWithLine($this->company);
    $job = ($this->pushed)()[0];
    $this->travelTo(now('Europe/Prague')->setTime(1, 10)->addDay());

    ($this->handle)($job->withFakeQueueInteractions());
    $job->assertReleased(delay: 20 * 60);
    expect(($this->state)()['renders'])->toBe([])->and($this->fake->rendered)->toBe([]);

    $this->travel(21)->minutes();
    ($this->handle)((clone $job)->withFakeQueueInteractions());
    expect(($this->state)()['renders'])->toHaveCount(1);
});

it('když údržba začne během renderu, uložení odmítnuté Files job vrátí do fronty', function () {
    ($this->maintenance)();
    $this->travelTo(now('Europe/Prague')->setTime(0, 59, 59));
    DocumentDrafts::issuedWithLine($this->company);
    $job = ($this->pushed)()[0]->withFakeQueueInteractions();
    app()->instance(PdfRenderer::class, new class($this->fake) implements PdfRenderer
    {
        public function __construct(private readonly FakeRenderer $fake) {}

        public function name(): string
        {
            return 'slow';
        }

        public function version(): string
        {
            return 'slow';
        }

        public function render(PdfSource $source): string
        {
            Carbon::setTestNow(Carbon::now()->addSeconds(11));

            return $this->fake->render($source);
        }
    });

    ($this->handle)($job);

    $job->assertReleased(delay: 30 * 60 - 10);
    expect(($this->state)())->toBe(['renders' => [], 'files' => [], 'events' => []]);
});

it('selhání renderu job zopakuje a nic neuloží', function () {
    DocumentDrafts::issuedWithLine($this->company);
    $job = ($this->pushed)()[0];
    $this->fake->fails = true;

    expect(fn () => ($this->handle)($job))->toThrow(RenderFailed::class)
        ->and($job->maxExceptions)->toBe(3)
        ->and(($this->state)())->toBe(['renders' => [], 'files' => [], 'events' => []]);
});

it('cizí firma řádek renderu nevidí a její job cizí doklad nevyrenderuje', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    $job = ($this->pushed)()[0];

    ($this->handle)(new RenderDocumentPdf($this->other->id, $id));
    expect(($this->state)()['renders'])->toBe([]);

    ($this->handle)($job);
    expect(($this->state)()['renders'])->toHaveCount(1)
        ->and(($this->state)($this->other->id))->toBe(['renders' => [], 'files' => [], 'events' => []])
        ->and(CompanyContext::run($this->other->id, fn () => Document::query()->whereKey($id)->exists()))->toBeFalse();
});

it('verze rendereru je výstup binárky Typstu; nedostupná binárka je RenderFailed', function () {
    expect(app(TypstRenderer::class)->version())->toStartWith('typst 0.15.1');

    Config::set('documents.pdf.typst.binary', '/bin/false');
    expect(fn () => app(TypstRenderer::class)->version())->toThrow(RenderFailed::class, 'Verze Typstu nejde zjistit.');
});

it('otisk šablony sedí s obsahem i cestou souborů ve složce, ne s její polohou', function () {
    $copy = function (string $name): string {
        $root = sys_get_temp_dir().'/template-'.$name.'-'.bin2hex(random_bytes(4));
        File::copyDirectory(base_path('tests/Fixtures/Typst/sample'), $root);
        File::ensureDirectoryExists($root.'/parts');
        File::put($root.'/parts/theme.typ', '#let accent = blue');

        return $root;
    };
    $version = fn (string $root): string => (new PdfSource($root, [], [], new DateTimeImmutable('@0')))->templateVersion();
    [$first, $second, $changed, $moved] = [$copy('a'), $copy('b'), $copy('c'), $copy('d')];
    File::put($changed.'/parts/theme.typ', '#let accent = red');
    File::move($moved.'/parts/theme.typ', $moved.'/parts/colors.typ');

    try {
        expect($version($first))->toMatch('/^[0-9a-f]{64}$/')->toBe($version($second))
            ->not->toBe($version($changed))->not->toBe($version($moved));
    } finally {
        array_map(File::deleteDirectory(...), [$first, $second, $changed, $moved]);
    }
});

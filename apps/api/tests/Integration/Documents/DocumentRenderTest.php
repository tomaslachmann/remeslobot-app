<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\RecordDocumentRender;
use App\Domain\Documents\Actions\RecordDocumentRenderFailure;
use App\Domain\Documents\Document;
use App\Domain\Documents\Pdf\Fake\FakeRenderer;
use App\Domain\Documents\Pdf\PdfRenderer;
use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Documents\Printing\DocumentPdf;
use App\Domain\Documents\Printing\PrintedDocument;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Documents\Rendering\RenderFailures;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Pdf\Poppler;
use Tests\Support\People;
use Tests\Support\Rooms;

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
            'job_id' => $document->job_id, 'person_id' => null, 'doc_type' => $document->doc_type, 'file_id' => $state['renders'][0]['file_id'], 'render_id' => $state['renders'][0]['id'],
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

it('nová verze rendereru (jiná písma nebo Typst) hotové PDF znovu nevykreslí', function () {
    DocumentDrafts::issuedWithLine($this->company);
    $job = ($this->pushed)()[0];
    ($this->handle)($job);
    $first = ($this->state)();

    config(['documents.pdf.renderer' => 'typst']);
    ($this->handle)($job);

    expect($first['renders'])->toHaveCount(1)->and(($this->state)())->toBe($first);
});

it('souběžné joby: druhý zápis stejným klíčem a vstupem vrátí první render, jiný vstup je konflikt', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    ($this->handle)(($this->pushed)()[0]);
    $first = ($this->state)();
    $render = $first['renders'][0];
    // Druhý job prošel kontrolou dřív, než první zapsal řádek: stejné bajty dají od Files tentýž soubor a akce běží
    // se stejným vstupem i klíčem jako v jobu.
    $record = fn (string $renderer) => app(Actions::class)->run(Actor::system($this->company->id),
        new RecordDocumentRender($id, $render['file_id'], $render['sha256'], $render['template_version'], $renderer), 'document_render:'.$id);

    $result = $record('fake');

    expect($result->ok())->toBeTrue()->and($result->data['render_id'])->toBe($render['id'])
        ->and(fn () => $record('jiná verze'))->toThrow(IdempotencyKeyConflict::class)
        ->and(($this->state)())->toBe($first);
});

it('druhé provedení akce pro tentýž doklad jiným klíčem nezapíše druhý řádek ani událost', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    ($this->handle)(($this->pushed)()[0]);
    $first = ($this->state)();
    $render = $first['renders'][0];

    $result = app(Actions::class)->run(Actor::system($this->company->id),
        new RecordDocumentRender($id, $render['file_id'], $render['sha256'], $render['template_version'], 'fake'), 'jiný-klíč:'.$id);

    expect($result->ok())->toBeTrue()->and($result->data['render_id'])->toBe($render['id'])
        ->and(($this->state)())->toBe($first);
});

it('render zapíše jen systém: řemeslník akcí neprojde', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    $pdf = "%PDF-1.7\nrender";
    $fileId = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream($pdf), 'document', $id, 'document');

    $result = app(Actions::class)->run($this->reader, new RecordDocumentRender($id, $fileId, hash('sha256', $pdf), str_repeat('a', 64), 'fake'));

    expect($result->rejectionCode('ok'))->toBe('system_required')
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('document_renders')->count()))->toBe(0);
});

it('PDF dokladu nejde smazat: třída uchování document výmaz nepovolí', function () {
    DocumentDrafts::issuedWithLine($this->company);
    ($this->handle)(($this->pushed)()[0]);
    $fileId = ($this->state)()['renders'][0]['file_id'];

    expect(fn () => app(Files::class)->delete(Actor::system($this->company->id), $fileId))
        ->toThrow(FileRejected::class, 'Výmaz souboru není povolen retenční třídou.')
        ->and(FileFixtures::contents(app(Files::class)->read($this->reader, $fileId)))->toStartWith('%PDF-');
});

it('akce zapíše jen soubor tohoto dokladu s otiskem jeho obsahu', function (string $case) {
    $id = DocumentDrafts::issuedWithLine($this->company);
    $other = DocumentDrafts::issuedWithLine($this->company);
    $jobs = ($this->pushed)();
    ($this->handle)($jobs[1]);
    $foreign = ($this->state)()['renders'][0];
    $pdf = "%PDF-1.7\nvlastní render";
    $own = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream($pdf), 'document', $id, 'document');
    [$fileId, $sha256] = $case === 'soubor jiného dokladu' ? [$foreign['file_id'], $foreign['sha256']] : [$own, hash('sha256', 'jiný obsah')];

    $result = app(Actions::class)->run(Actor::system($this->company->id), new RecordDocumentRender($id, $fileId, $sha256, str_repeat('a', 64), 'fake'));

    expect($foreign['document_id'])->toBe($other)->and($result->rejectionCode('ok'))->toBe('render_file_mismatch')
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('document_renders')->where('document_id', $id)->exists()))->toBeFalse();
})->with(['soubor jiného dokladu', 'nesedící otisk']);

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

it('pokusy došly: chyba do logu, jedna událost selhání a jedno oznámení u zakázky; hotový render nedostane nic', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    $job = ($this->pushed)()[0];
    Log::spy();
    $notices = fn () => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('type', 'notice')
        ->get(['subject_type', 'subject_id', 'payload'])->map(fn ($row) => [$row->subject_type, $row->subject_id, json_decode($row->payload, true)['text']])->all());
    $failures = fn () => CompanyContext::run($this->company->id, fn () => DB::table('domain_events')->where('type', 'document.pdf_render_failed')
        ->get(['aggregate_id', 'payload'])->map(fn ($row) => [$row->aggregate_id, json_decode($row->payload, true)])->all());

    $job->failed(new RenderFailed('Render PDF selhal (fake).'));
    $job->failed(new RenderFailed('Render PDF selhal (fake).'));

    $document = DocumentDrafts::load($this->company, $id);
    expect($notices())->toBe([['job', $document->job_id, RenderFailures::NOTICE]])
        ->and($failures())->toEqual([[$id, ['job_id' => $document->job_id, 'person_id' => null, 'doc_type' => 'invoice', 'attempts' => 1, 'exception' => 'render_failed']]]);
    Log::shouldHaveReceived('error')->with('PDF vystaveného dokladu nevzniklo ani po všech pokusech.', [
        'company_id' => $this->company->id, 'document_id' => $id, 'attempts' => 1, 'exception' => RenderFailed::class,
    ])->twice();

    $done = DocumentDrafts::issuedWithLine($this->company);
    $doneJob = ($this->pushed)()[0];
    ($this->handle)($doneJob);
    $doneJob->failed(null);
    expect($notices())->toHaveCount(1)->and($failures())->toHaveCount(1)->and($done)->not->toBe($id);
});

it('selhání renderu je na doklad nejvýš jedno: druhé provedení akce ani souběžná selhání druhou událost nezapíšou', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    $failures = fn () => CompanyContext::run($this->company->id, fn () => DB::table('domain_events')->where('type', 'document.pdf_render_failed')->count());
    $record = fn (int $attempts) => app(Actions::class)->run(Actor::system($this->company->id), new RecordDocumentRenderFailure($id, $attempts, 'render_failed'));

    expect($record(3)->ok())->toBeTrue()->and($record(4)->data['job_id'])->toBe(DocumentDrafts::load($this->company, $id)->job_id)
        ->and($failures())->toBe(1);

    // Souběh: druhé spojení drží zámek dokladu, dokud na něj oba procesy nečekají (vzor `PaymentConcurrencyTest`).
    $other = DocumentDrafts::issuedWithLine($this->company);
    $script = <<<'PHP'
        Illuminate\Support\Facades\DB::statement("set application_name = 'render_failure_race'");
        $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[1]), new App\Domain\Documents\Actions\RecordDocumentRenderFailure($argv[2], 3, 'render_failed'));
        echo $result->ok() ? 'ok' : $result->rejectionCode('rejected');
        PHP;
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $owner->select('select id from documents where id = ? for update', [$other]);
        $processes = [AppProcess::start($script, [$this->company->id, $other]), AppProcess::start($script, [$this->company->id, $other])];
        AppProcess::waitUntilBlocked('render_failure_race', 2, $processes);
    } finally {
        $owner->rollBack();
    }
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))->and($process->getOutput())->toBe('ok');
    }

    expect(CompanyContext::run($this->company->id, fn () => DB::table('domain_events')->where('type', 'document.pdf_render_failed')->where('aggregate_id', $other)->count()))->toBe(1);
});

it('neznámá výjimka je v události jako other a oznámení vznikne', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);
    $exception = new class('dlouhý název třídy s daty dokladu') extends RuntimeException {};

    ($this->pushed)()[0]->failed($exception);

    $payload = CompanyContext::run($this->company->id, fn () => json_decode((string) DB::table('domain_events')->where('type', 'document.pdf_render_failed')->value('payload'), true));
    expect($payload['exception'])->toBe('other')
        ->and(RenderFailures::kind(FileRejected::tooLarge()))->toBe('file_rejected')
        ->and(RenderFailures::kind(null))->toBe('unknown')
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('type', 'notice')->where('subject_id', DocumentDrafts::load($this->company, $id)->job_id)->count()))->toBe(1);
});

it('doklad na člověka bez zakázky: oznámení o chybějícím PDF jde do místnosti člověka, bez místnosti zůstane jen událost (#1885)', function () {
    $issuedOn = function (string $person): string {
        DocumentDrafts::withDocumentDetails($this->company);
        $id = CompanyActions::string(CompanyActions::run($this->company, CreateDocumentDraft::forPerson($person, InvoiceType::NAME))->data['document_id'] ?? null, 'Koncept na člověka nevznikl.');
        DocumentDrafts::issue($this->company, $id);
        ($this->pushed)()[0]->failed(new RenderFailed('Render PDF selhal (fake).'));

        return $id;
    };
    // Doklad bez jména odběratele nejde vystavit: člověk se jménem dostane místnost první zprávou.
    $person = People::create($this->company, 'Jana Horáková', '+420777100300');
    $room = Rooms::sms($this->company, '+420777100300')->roomId;
    $notices = fn () => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('type', 'notice')
        ->get(['subject_type', 'subject_id', 'payload'])->map(fn ($row) => [$row->subject_type, $row->subject_id, json_decode($row->payload, true)['text']])->all());

    $withRoom = $issuedOn($person);
    $withoutRoom = $issuedOn(People::create($this->company, 'Petr Svoboda', '+420777100301'));

    expect($notices())->toBe([['room', $room, RenderFailures::NOTICE]])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('domain_events')->where('type', 'document.pdf_render_failed')->orderBy('aggregate_id')->pluck('aggregate_id')->all()))
        ->toEqualCanonicalizing([$withRoom, $withoutRoom]);
});

it('doklad sloučeného člověka: oznámení o chybějícím PDF jde do místnosti výsledného člověka (#1885, L3)', function () {
    DocumentDrafts::withDocumentDetails($this->company);
    $into = People::create($this->company, 'Jana Horáková', '+420777100301');
    $from = People::create($this->company, 'Jana Horáková', '+420777100300');
    Rooms::sms($this->company, '+420777100300', roomPersonId: $from);
    $id = CompanyActions::string(CompanyActions::run($this->company, CreateDocumentDraft::forPerson($from, InvoiceType::NAME))->data['document_id'] ?? null, 'Koncept na člověka nevznikl.');
    DocumentDrafts::issue($this->company, $id);
    People::merge($this->company, $from, $into);

    ($this->pushed)()[0]->failed(new RenderFailed('Render PDF selhal (fake).'));

    $subjects = CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('type', 'notice')->pluck('subject_id')->all());
    $current = CompanyContext::run($this->company->id, fn () => RoomCustomer::roomIdOfPerson($into));
    // Po sloučení vede místnost sloučeného jinam: oznámení patří do místnosti výsledného člověka.
    expect($current)->toBeString()->and($subjects)->toBe([$current]);
});

it('selhání renderu zapíše jen systém', function () {
    $id = DocumentDrafts::issuedWithLine($this->company);

    $result = app(Actions::class)->run($this->reader, new RecordDocumentRenderFailure($id, 3, 'render_failed'));

    expect($result->rejectionCode('ok'))->toBe('system_required')
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('domain_events')->where('type', 'document.pdf_render_failed')->count()))->toBe(0);
});

it('skutečný Typst: PDF/A-3 s přílohou ISDOC projde uložením přes Files beze změny', function () {
    config(['documents.pdf.renderer' => 'typst']);
    $id = DocumentDrafts::issuedWithLine($this->company);
    ($this->handle)(($this->pushed)()[0]);

    $render = ($this->state)()['renders'][0];
    $pdf = FileFixtures::contents(app(Files::class)->read($this->reader, $render['file_id']));
    $number = CompanyContext::run($this->company->id, fn () => PrintedDocument::of(DocumentDrafts::load($this->company, $id))['number']);
    expect(hash('sha256', $pdf))->toBe($render['sha256'])
        ->and($render['renderer_version'])->toStartWith('typst 0.15.1')->toContain(' fonts:')
        ->and(Poppler::run($pdf, 'pdfinfo', '-meta'))->toContain('<pdfaid:part>3</pdfaid:part>')
        ->and(Poppler::run($pdf, 'pdfdetach', '-list'))->toContain($number.'.isdoc');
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

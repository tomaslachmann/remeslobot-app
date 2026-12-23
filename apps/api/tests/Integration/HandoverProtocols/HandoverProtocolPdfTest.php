<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Documents\Pdf\Fake\FakeRenderer;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Documents\Pdf\Typst\TypstRenderer;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ConvertImageFile;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\RecordHandoverRender;
use App\Domain\HandoverProtocols\Actions\RecordHandoverRenderFailure;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\Pdf\HandoverPdf;
use App\Domain\HandoverProtocols\Pdf\RenderHandoverPdf;
use App\Domain\HandoverProtocols\Signing\HandoverSignatureRetention;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\Actions\RunStatement;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\Pdf\Poppler;
use Tests\Support\People;

/*
 * PDF podepsaného předávacího protokolu (#1952, #279 díl 3) přes stávající render dokladů (#1452). Render je fake
 * (phpunit.xml), jeden test šablonu renderuje skutečným Typstem. Protokol podepisuje akce podpisu (#1951); render pošle
 * do fronty konzument události `handover_protocol.signed`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník protokol podepíše | konzument pošle render do fronty, PDF vznikne a člen firmy ho stáhne přes API |
 * | protokol je podepsaný | vznikne PDF se stranami jako u dokladu, prací, výhradami, fotkami a podpisem; soubor zakázky, řádek renderu, událost bez obsahu |
 * | fotka protokolu se maže | databáze to odmítne, v PDF tedy nemůže chybět |
 * | nahraná fotka z iPhonu (HEIC) | PDF ji vloží převedenou na JPEG (#1961), skutečný Typst ji vykreslí |
 * | nahraná fotka ještě čeká na převod | render selže k opakování |
 * | převod se do 15 minut od kontroly virů nespustil (ztracený job) | render nečeká, HEIC vynechá s poznámkou |
 * | fotka, kterou PDF vložit neumí (systémový HEIC bez převodu, jiný typ souboru) | PDF vznikne bez ní s viditelnou poznámkou |
 * | podpis, který PDF vložit neumí, nebo soubor čekající na kontrolu virů | render selže k opakování, nic se neuloží; po pokusech jedno oznámení |
 * | okno údržby kontroly virů | job se vrátí do fronty a po něm doběhne |
 * | opakovaný job | nic se nezdvojí |
 * | protokol není podepsaný | PDF nevzniká; akce i databáze zápis renderu odmítnou |
 * | render PDF selže, pokusy došly | log, jedna událost k ručnímu ověření a jedno oznámení u zakázky |
 * | člen firmy čte PDF přes API | uložené bajty; nepodepsaný, bez renderu a cizí firma 404 |
 * | řádek renderu | nejde změnit ani smazat; cizí firma ho nevidí |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    $this->travelTo('2026-12-12 15:30:00');
    Queue::fake([ScanFileObject::class, RenderHandoverPdf::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    ['token' => $this->token, 'company' => $companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
    $this->customer = People::create($this->company, 'Jana Nováková', '+420602555111');
    $this->job = Jobs::create($this->company, $this->customer, 'Koupelna Nováková');
    $this->tradesman = Actor::tradesman($companyId, (string) $user->id);
    $this->fake = app(FakeRenderer::class);
    $this->file = fn (string $bytes): string => app(Files::class)
        ->storeTrusted(Actor::system($companyId), FileFixtures::stream($bytes), 'job', $this->job, 'communication');
    $this->protocol = function (array $photos = [], ?string $reservations = 'Spára u vany se dodělá.'): string {
        $content = new HandoverContent('Obklad koupelny a nová baterie.', $reservations, $photos);
        $result = CompanyActions::run($this->company, new DraftHandoverProtocol($this->job, $content), actor: $this->tradesman);

        return CompanyActions::string($result->data['protocol_id'] ?? null, 'Protokol nevznikl.');
    };
    // Zákazník podepíše prstem: obrázek podpisu je soubor zakázky třídy podpisu, protokol podepíše akce podpisu.
    $this->sign = function (string $id, string $bytes): void {
        $signature = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream($bytes), 'job', $this->job, HandoverSignatureRetention::NAME);
        expect(CompanyActions::run($this->company, new SignHandoverProtocol($id, 1, $signature), actor: $this->tradesman)->ok())->toBeTrue();
    };
    // Konzumenti logu událostí jedno kolo; vrátí joby renderu, které přitom přibyly ve frontě.
    $this->pushed = function (): array {
        $before = count(Queue::pushed(RenderHandoverPdf::class));
        test()->artisan('events:work', ['--once' => true])->assertSuccessful();

        return array_slice(Queue::pushed(RenderHandoverPdf::class)->all(), $before);
    };
    $this->notices = fn () => CompanyContext::run($companyId, fn () => DB::table('proposals')->where('type', 'notice')
        ->get(['subject_type', 'subject_id', 'payload'])->map(fn ($row) => [$row->subject_type, $row->subject_id, json_decode($row->payload, true)['text']])->all());
    $this->render = fn (string $id) => app()->call([new RenderHandoverPdf($companyId, $id), 'handle']);
    $this->state = fn () => CompanyContext::run($companyId, fn () => [
        'renders' => DB::table('handover_protocol_renders')->get()->map(fn ($row) => (array) $row)->all(),
        'pdfs' => DB::table('files')->where('retention_class', 'handover_protocol')->get(['id', 'subject_type', 'subject_id'])->map(fn ($row) => (array) $row)->all(),
        'events' => DB::table('domain_events')->where('type', 'like', 'handover_protocol.pdf%')->get(['type', 'aggregate_id', 'payload'])
            ->map(fn ($row) => [$row->type, $row->aggregate_id, json_decode($row->payload, true)])->all(),
    ]);
    $this->get = fn (string $protocol, ?string $token = null): TestResponse => $this->withToken($token ?? $this->token)
        ->withHeader('Accept', 'application/json')->get("/api/companies/{$companyId}/handover-protocols/{$protocol}/pdf");
});

it('podepsaný protokol: PDF se stranami jako u dokladu, prací, výhradami, fotkami a podpisem jako soubor zakázky, řádek renderu a událost bez obsahu', function () {
    DocumentDrafts::withDocumentDetails($this->company);
    [$first, $second] = [($this->file)(FileFixtures::png('a')), ($this->file)(FileFixtures::png('b'))];
    $id = ($this->protocol)([$second, $first]);
    ($this->sign)($id, FileFixtures::png('podpis'));

    ($this->render)($id);

    $state = ($this->state)();
    $source = $this->fake->rendered[0];
    expect($this->fake->rendered)->toHaveCount(1)
        ->and($source->template)->toBe(resource_path('typst/handover'))
        ->and($source->createdAt->format(DATE_ATOM))->toBe('2026-12-12T15:30:00+00:00')
        ->and($source->data)->toBe([
            'title' => 'Předávací protokol',
            'company' => ['name' => $this->company->name, 'street' => 'Dlouhá 12', 'city' => "110\u{00A0}00 Praha", 'country' => null, 'ico' => '12345678', 'dic' => 'CZ12345678'],
            'job' => 'Koupelna Nováková',
            'customer' => ['name' => 'Jana Nováková', 'street' => '', 'city' => '', 'country' => null, 'ico' => null, 'dic' => null],
            'signed' => "12.\u{00A0}12.\u{00A0}2026", 'work' => 'Obklad koupelny a nová baterie.', 'reservations' => 'Spára u vany se dodělá.',
            'photos' => ['photo-01.png', 'photo-02.png'], 'photo_notes' => [], 'signature' => 'signature.png',
        ])
        ->and($source->attachments)->toBe(['photo-01.png' => FileFixtures::png('b'), 'photo-02.png' => FileFixtures::png('a'), 'signature.png' => FileFixtures::png('podpis')])
        ->and($state['renders'])->toHaveCount(1)
        ->and($state['renders'][0])->toMatchArray(['protocol_id' => $id, 'renderer_version' => 'fake', 'template_version' => $source->templateVersion()])
        ->and($state['pdfs'])->toBe([['id' => $state['renders'][0]['file_id'], 'subject_type' => 'job', 'subject_id' => $this->job]])
        ->and($state['events'])->toBe([['handover_protocol.pdf_rendered', $id, [
            'job_id' => $this->job, 'file_id' => $state['renders'][0]['file_id'], 'render_id' => $state['renders'][0]['id'],
        ]]]);
});

it('opakovaný job nic nezdvojí a protokol bez výhrad a fotek má jen práci a podpis', function () {
    $id = ($this->protocol)([], null);
    ($this->sign)($id, FileFixtures::png('podpis'));

    ($this->render)($id);
    $first = ($this->state)();
    ($this->render)($id);

    expect(($this->state)())->toBe($first)->and($this->fake->rendered)->toHaveCount(1)
        ->and($this->fake->rendered[0]->data)->toMatchArray(['reservations' => null, 'photos' => [], 'signature' => 'signature.png']);
});

it('zákazník podepíše: konzument pošle jeden render do fronty, PDF vznikne a člen firmy ho stáhne; koncept render nedostane', function () {
    $id = ($this->protocol)();
    expect(($this->pushed)())->toBe([]);
    ($this->get)($id)->assertNotFound();

    ($this->sign)($id, FileFixtures::png('podpis'));
    $jobs = ($this->pushed)();

    expect(array_map(fn (RenderHandoverPdf $job) => [$job->companyId, $job->protocolId], $jobs))->toBe([[$this->company->id, $id]]);
    app()->call([$jobs[0], 'handle']);
    $response = ($this->get)($id);
    $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(hash('sha256', $response->streamedContent()))->toBe(($this->state)()['renders'][0]['sha256'])
        ->and($this->fake->rendered[0]->attachments['signature.png'])->toBe(FileFixtures::png('podpis'))
        ->and(($this->pushed)())->toBe([]);
});

it('nepodepsaný protokol PDF nemá: job nic nevyrenderuje, akce i databáze zápis renderu odmítnou', function () {
    $id = ($this->protocol)();
    $file = ($this->file)('%PDF-ruční');

    ($this->render)($id);
    $result = app(Actions::class)->run(Actor::system($this->company->id), new RecordHandoverRender($id, $file, hash('sha256', '%PDF-ruční'), str_repeat('a', 64), 'fake'));

    expect($this->fake->rendered)->toBe([])->and(($this->state)())->toBe(['renders' => [], 'pdfs' => [], 'events' => []])
        ->and($result->ok())->toBeFalse()->and($result->rejectionCode(''))->toBe(RecordHandoverRender::NOT_SIGNED)
        ->and(fn () => CompanyActions::run($this->company, new RunStatement(
            "insert into handover_protocol_renders (id, company_id, protocol_id, file_id, sha256, template_version, renderer_version, rendered_at) values (gen_random_uuid(), ?, ?, ?, ?, ?, 'fake', now())",
            [$this->company->id, $id, $file, hash('sha256', '%PDF-ruční'), str_repeat('a', 64)],
        )))->toThrow(QueryException::class, 'handover_protocol_render_needs_signature');
});

it('render zapíše jen systém a jen soubor zakázky protokolu se sedícím otiskem', function () {
    $id = ($this->protocol)();
    ($this->sign)($id, FileFixtures::png('podpis'));
    $file = ($this->file)('%PDF-ruční');
    $record = fn (string $sha, ?Actor $actor = null, string $template = 'a') => app(Actions::class)
        ->run($actor ?? Actor::system($this->company->id), new RecordHandoverRender($id, $file, $sha, str_repeat($template, 64), 'fake'));

    expect($record(hash('sha256', '%PDF-jiné'))->rejectionCode(''))->toBe('render_file_mismatch')
        ->and($record(hash('sha256', '%PDF-ruční'), $this->tradesman)->rejectionCode(''))->toBe('system_required')
        ->and(($this->state)()['renders'])->toBe([]);

    // Druhý zápis (jiná verze šablony mezi pokusy) vrátí první řádek a událost nezdvojí.
    $first = $record(hash('sha256', '%PDF-ruční'))->data;
    expect($record(hash('sha256', '%PDF-ruční'), template: 'b')->data)->toBe($first)
        ->and(($this->state)()['renders'])->toHaveCount(1)->and(($this->state)()['events'])->toHaveCount(1);
});

it('pokusy došly: chyba do logu, jedna událost k ručnímu ověření a jedno oznámení u zakázky; hotový render nedostane nic', function () {
    $id = ($this->protocol)();
    ($this->sign)($id, FileFixtures::png('podpis'));
    $this->fake->fails = true;
    $job = new RenderHandoverPdf($this->company->id, $id);
    Log::spy();
    $notices = $this->notices;

    expect(fn () => app()->call([$job, 'handle']))->toThrow(RenderFailed::class);
    $job->failed(new RenderFailed('Render PDF selhal (fake).'));
    $job->failed(new RenderFailed('Render PDF selhal (fake).'));

    expect($notices())->toBe([['job', $this->job, RenderHandoverPdf::NOTICE]])
        ->and(($this->state)()['events'])->toBe([['handover_protocol.pdf_render_failed', $id, ['job_id' => $this->job, 'attempts' => 1, 'exception' => 'render_failed']]]);
    Log::shouldHaveReceived('error')->with('PDF podepsaného předávacího protokolu nevzniklo ani po všech pokusech.', [
        'company_id' => $this->company->id, 'protocol_id' => $id, 'attempts' => 1, 'exception' => RenderFailed::class,
    ])->twice();

    $this->fake->fails = false;
    ($this->render)($id);
    $job->failed(null);
    $after = app(Actions::class)->run(Actor::system($this->company->id), new RecordHandoverRenderFailure($id, 3, 'render_failed'));
    expect($notices())->toHaveCount(1)->and(($this->state)()['events'])->toHaveCount(2)->and($after->data['job_id'])->toBeNull();
});

it('fotka, kterou PDF vložit neumí (HEIC, jiný typ souboru), PDF vynechá s viditelnou poznámkou; ostatní fotky a podpis zůstanou', function () {
    $heic = "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic".str_repeat("\0", 32);
    $id = ($this->protocol)([($this->file)(FileFixtures::png('a')), ($this->file)($heic), ($this->file)('%PDF-1.7 místo fotky')]);
    ($this->sign)($id, FileFixtures::png('podpis'));

    ($this->render)($id);

    expect($this->fake->rendered[0]->data)->toMatchArray(['photos' => ['photo-01.png'], 'signature' => 'signature.png', 'photo_notes' => [
        'Fotku č. 2 se nepodařilo vložit do PDF: je ve formátu, který PDF neumí zobrazit. Fotka zůstává uložená u zakázky.',
        'Fotku č. 3 se nepodařilo vložit do PDF: je ve formátu, který PDF neumí zobrazit. Fotka zůstává uložená u zakázky.',
    ]])
        ->and(array_keys($this->fake->rendered[0]->attachments))->toBe(['photo-01.png', 'signature.png'])
        ->and(($this->state)()['renders'])->toHaveCount(1);
});

it('fotku protokolu nejde smazat, takže v PDF nemůže chybět', function () {
    $photo = ($this->file)(FileFixtures::png('a'));
    ($this->sign)(($this->protocol)([$photo]), FileFixtures::png('podpis'));

    expect(fn () => CompanyActions::run($this->company, new RunStatement('delete from files where id = ?', [$photo])))
        ->toThrow(QueryException::class, 'handover_protocol_photos');
});

it('nahraná fotka z iPhonu (HEIC) se vloží převedená na JPEG a Typst ji vykreslí; fotka čekající na převod render odloží, nejvýš 15 minut', function () {
    // Nahrání zákazníkem: kontrola virů (job z fronty), pak převod po čistém výsledku (synchronní fronta).
    $upload = function (string $bytes): string {
        $id = app(Files::class)->storeIncoming(Actor::system($this->company->id), FileFixtures::stream($bytes), 'job', $this->job, 'communication');
        $this->artisan('events:work', ['--once' => true])->assertSuccessful();
        app()->call([Queue::pushed(ScanFileObject::class)->last(), 'handle']);
        $this->artisan('events:work', ['--once' => true])->assertSuccessful();

        return $id;
    };
    // Platné PNG 1 × 1 jako v testu se skutečným Typstem níž.
    $signature = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true);
    $heic = (string) file_get_contents(base_path('tests/Fixtures/Files/photo.heic'));
    $id = ($this->protocol)([$upload($heic)]);
    ($this->sign)($id, $signature);
    $source = app(HandoverPdf::class)->source($this->company->id, $id) ?? throw new RuntimeException('Zdroj PDF nevznikl.');
    // Job převodu se nespustí (ztracený): render čeká, po 15 minutách od kontroly virů už ne. Jiné bajty než první HEIC.
    Queue::fake([ScanFileObject::class, RenderHandoverPdf::class, ConvertImageFile::class]);
    $waiting = ($this->protocol)([$upload($heic."\0")]);
    ($this->sign)($waiting, FileFixtures::png('podpis'));

    expect($source->data)->toMatchArray(['photos' => ['photo-01.jpg'], 'photo_notes' => [], 'signature' => 'signature.png'])
        ->and(getimagesizefromstring($source->attachments['photo-01.jpg'])[2] ?? null)->toBe(IMAGETYPE_JPEG)
        ->and($source->attachments['signature.png'])->toBe($signature)
        ->and(Poppler::run(app(TypstRenderer::class)->render($source), 'pdfimages', '-list'))->toContain('jpeg')
        ->and(fn () => ($this->render)($waiting))->toThrow(RenderFailed::class, 'se ještě převádí');
    $this->travel(14)->minutes();
    expect(fn () => ($this->render)($waiting))->toThrow(RenderFailed::class, 'se ještě převádí')
        ->and(($this->state)()['renders'])->toBe([]);

    $this->travel(2)->minutes();
    ($this->render)($waiting);
    expect($this->fake->rendered[0]->data)->toMatchArray(['photos' => [], 'photo_notes' => [
        'Fotku č. 1 se nepodařilo vložit do PDF: je ve formátu, který PDF neumí zobrazit. Fotka zůstává uložená u zakázky.',
    ]])->and(($this->state)()['renders'])->toHaveCount(1);
});

it('podpis, který PDF vložit neumí, a fotka čekající na kontrolu virů: render selže k opakování a nic neuloží; po pokusech jedno oznámení', function () {
    $badSignature = ($this->protocol)();
    // HEIC z iPhonu: API podpisu ho jako obrázek přijme, PDF ho vložit neumí.
    ($this->sign)($badSignature, "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic".str_repeat("\0", 32));
    $pending = app(Files::class)->storeIncoming(Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png('čeká')), 'job', $this->job, 'communication');
    $scanning = ($this->protocol)([$pending]);
    ($this->sign)($scanning, FileFixtures::png('podpis'));

    expect(fn () => ($this->render)($badSignature))->toThrow(RenderFailed::class, 'Podpis předávacího protokolu nejde vložit do PDF.')
        ->and(fn () => ($this->render)($scanning))->toThrow(RenderFailed::class, 'ještě čeká na kontrolu virů')
        ->and($this->fake->rendered)->toBe([])
        ->and(($this->state)())->toBe(['renders' => [], 'pdfs' => [], 'events' => []]);

    // Nevložitelný podpis se opakováním nespraví: když pokusy dojdou, řemeslník dostane u zakázky jedno oznámení.
    $job = new RenderHandoverPdf($this->company->id, $badSignature);
    $job->failed(new RenderFailed('Podpis předávacího protokolu nejde vložit do PDF.'));
    $job->failed(new RenderFailed('Podpis předávacího protokolu nejde vložit do PDF.'));
    expect(($this->notices)())->toBe([['job', $this->job, RenderHandoverPdf::NOTICE]])
        ->and(($this->state)()['events'])->toHaveCount(1);
});

it('v okně údržby kontroly virů se job vrátí do fronty a po něm doběhne', function () {
    config(['files.maintenance.enabled' => true, 'files.maintenance.start' => '01:00', 'files.maintenance.minutes' => 30, 'files.maintenance.timezone' => 'Europe/Prague']);
    $this->travelTo(now('Europe/Prague')->setTime(12, 0));
    $id = ($this->protocol)();
    ($this->sign)($id, FileFixtures::png('podpis'));
    $job = new RenderHandoverPdf($this->company->id, $id);
    $this->travelTo(now('Europe/Prague')->setTime(1, 10)->addDay());

    app()->call([$job->withFakeQueueInteractions(), 'handle']);
    $job->assertReleased(delay: 20 * 60);
    expect(($this->state)()['renders'])->toBe([])->and($this->fake->rendered)->toBe([]);

    $this->travel(21)->minutes();
    ($this->render)($id);
    expect(($this->state)()['renders'])->toHaveCount(1);
});

it('člen firmy čte uložené PDF; nepodepsaný, bez renderu, cizí firma i cizí protokol jsou 404', function () {
    $path = '/companies/{company}/handover-protocols/{protocol}/pdf';
    $id = ($this->protocol)();
    $notFound = function (TestResponse $response) use ($path): void {
        $response->assertNotFound();
        ApiContract::matches($response, 'get', $path);
    };
    $notFound(($this->get)($id));
    ($this->sign)($id, FileFixtures::png('podpis'));
    $notFound(($this->get)($id));
    ($this->render)($id);

    $response = ($this->get)($id);

    $response->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Disposition', "inline; filename=predavaci-protokol-{$id}.pdf");
    expect(hash('sha256', $response->streamedContent()))->toBe(($this->state)()['renders'][0]['sha256'])
        ->and($this->fake->rendered)->toHaveCount(1);
    ['token' => $stranger] = CompanyDetailsApi::owner($this);
    $notFound(($this->get)($id, $stranger));
    $notFound(($this->get)('0193a0b4-0000-7000-8000-000000000000'));
});

it('řádek renderu nejde změnit ani smazat a cizí firma ho nevidí', function () {
    $id = ($this->protocol)();
    ($this->sign)($id, FileFixtures::png('podpis'));
    ($this->render)($id);
    $other = Companies::create('Cizí');

    foreach (["update handover_protocol_renders set renderer_version = 'x'", 'delete from handover_protocol_renders'] as $statement) {
        expect(fn () => CompanyActions::run($this->company, new RunStatement($statement, [])))->toThrow(QueryException::class, 'handover_protocol_render_is_immutable');
    }
    expect(CompanyContext::run($other->id, fn () => DB::table('handover_protocol_renders')->count()))->toBe(0);
});

it('šablona se skutečným Typstem: PDF/A se stranami, prací, výhradami, fotkami, poznámkou k nevložené fotce a podpisem', function () {
    DocumentDrafts::withDocumentDetails($this->company);
    // Platné PNG 1 × 1 (`FileFixtures::png` má poškozené CRC, které Typst nedekóduje); data za IEND dekodér přeskočí.
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true);
    $id = ($this->protocol)([($this->file)($png.'fotka'), ($this->file)('%PDF-1.7 místo fotky')]);
    ($this->sign)($id, $png.'podpis');
    $source = app(HandoverPdf::class)->source($this->company->id, $id) ?? throw new RuntimeException('Zdroj PDF nevznikl.');

    $pdf = app(TypstRenderer::class)->render($source);

    expect(Poppler::flat(Poppler::text($pdf)))->toContain(
        'Předávací protokol', 'Koupelna Nováková', 'ZHOTOVITEL', 'IČO 12345678', 'Dlouhá 12', 'ZÁKAZNÍK', 'Jana Nováková',
        'PŘEDANÁ PRÁCE', 'Obklad koupelny a nová baterie.', 'VÝHRADY', 'Spára u vany se dodělá.', 'FOTKY', 'Fotku č. 2 se nepodařilo vložit do PDF',
        'PODPIS ZÁKAZNÍKA', 'Podepsáno 12. 12. 2026',
    )->and(Poppler::run($pdf, 'pdfinfo'))->toContain('PDF version:');
});

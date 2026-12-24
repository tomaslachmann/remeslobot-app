<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\RejectedMissingAggregate;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\DraftPaper\DraftPaperTool;
use App\Domain\Assistant\Tools\DraftPaper\PaperPdfRetry;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Pdf\Fake\FakeRenderer;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\DiscardPaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Actions\RecordPaperRender;
use App\Domain\Papers\Files\Retention\PaperPdfRetention;
use App\Domain\Papers\Files\Subject\PaperSubject;
use App\Domain\Papers\Formats\Word\WordFormat;
use App\Domain\Papers\Pdf\RenderedPaperPdf;
use App\Domain\Papers\Pdf\RenderPaperPdf;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * PDF dokumentu (#2286) společným renderem dokladů (`StoreRenderedPdf`). Render je tu fake (phpunit.xml), šablonu se
 * skutečným Typstem zkouší `PaperTemplateTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | dokument vznikne | konzument pošle jeden render, PDF jde stáhnout; zdroj je snímek verze |
 * | dokument se upraví | staré PDF se už nevydá, po renderu jde stáhnout nové; render nahrazené verze se přeskočí |
 * | firma se po zápisu přejmenuje | PDF nese údaje ze snímku verze |
 * | zahozený dokument | nic se nerenderuje, čtení PDF odmítne větou, že dokument už není; oznámení nevznikne |
 * | opakovaný job | nic se nezdvojí |
 * | fotka, kterou PDF vložit neumí, nebo už není | PDF vznikne s poznámkou |
 * | fotka čeká na kontrolu virů | render selže k opakování |
 * | pokusy došly | log, jedna událost a oznámení řemeslníkovi na verzi; čtení PDF odmítne s větou |
 * | pokusy došly u člověka s místností, bez zakázky | jedno oznámení v jeho místnosti |
 * | selhal jen Word (#2287) | zapíše se událost a oznámení o Wordu; PDF není odmítnuté a nový pokus o něj nevznikne |
 * | řemeslník chce zkusit znovu (`draft_paper` bez změny) | nový render; po dalším selhání další oznámení, opakování téže úlohy žádné; s hotovým PDF se nic neposílá |
 * | render zapíše | jen systém a jen soubor tohoto dokumentu se sedícím otiskem |
 * | dokument během renderu smazal výmaz člověka | zápis i uložení PDF se odmítne, oznámení nevznikne, čtení řekne, že dokument už není |
 * | řádek renderu | nejde změnit; u zamčeného dokumentu ani smazat; s dokumentem zmizí a soubor pak jde smazat |
 * | cizí firma | 404, řádek nevidí |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    $this->travelTo('2026-12-12 15:30:00');
    Queue::fake([ScanFileObject::class, RenderPaperPdf::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    ['token' => $this->token, 'company' => $companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($companyId);
    $this->customer = People::create($this->company, 'Jana Nováková', '+420602555111');
    $this->job = Jobs::create($this->company, $this->customer, 'Koupelna Nováková');
    $this->tradesman = Actor::tradesman($companyId, (string) $user->id);
    $this->system = Actor::system($companyId);
    $this->fake = app(FakeRenderer::class);
    $this->file = fn (string $bytes, string $type = 'job', ?string $id = null): string => app(Files::class)
        ->storeTrusted($this->system, FileFixtures::stream($bytes), $type, $id ?? $this->job, 'communication');
    $this->create = fn (array $blocks = [['type' => 'paragraph', 'slots' => ['text' => 'Záruka 24 měsíců.']]], array $signers = [], bool $onJob = true): string => CompanyActions::string(
        CompanyActions::run($this->company, new CreatePaper($onJob ? $this->job : null, $onJob ? null : $this->customer, 'Záruční list', $blocks, $signers), actor: $this->tradesman)->data['paper_id'] ?? null,
        'Dokument nevznikl.',
    );
    $this->edit = fn (string $id, int $version, string $title) => expect(CompanyActions::run($this->company, new EditPaper($id, $version, title: $title), actor: $this->tradesman)->ok())->toBeTrue();
    $this->render = fn (string $id, int $number = 1) => app()->call([new RenderPaperPdf($companyId, $id, $number), 'handle']);
    $this->sql = fn (string $sql, array $bindings = []) => CompanyActions::run($this->company, new RunStatement($sql, $bindings));
    // Konzumenti logu událostí jedno kolo; vrátí joby renderu, které přitom přibyly ve frontě.
    $this->pushed = function (): array {
        $before = count(Queue::pushed(RenderPaperPdf::class));
        test()->artisan('events:work', ['--once' => true])->assertSuccessful();

        return array_slice(Queue::pushed(RenderPaperPdf::class)->all(), $before);
    };
    $this->state = fn () => CompanyContext::run($companyId, fn () => [
        'renders' => DB::table('paper_renders')->orderBy('rendered_at')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'pdfs' => DB::table('files')->where('retention_class', 'paper')->orderBy('id')->get(['id', 'subject_type', 'subject_id'])->map(fn ($row) => (array) $row)->all(),
        'events' => DB::table('domain_events')->where('type', 'like', 'paper.pdf%')->orderBy('seq')->get(['type', 'aggregate_id', 'payload'])
            ->map(fn ($row) => [$row->type, $row->aggregate_id, json_decode($row->payload, true)])->all(),
        'notices' => DB::table('proposals')->count(),
    ]);
    $this->get = fn (string $paper, ?string $token = null): TestResponse => $this->withToken($token ?? $this->token)
        ->withHeader('Accept', 'application/json')->get("/api/companies/{$companyId}/papers/{$paper}/pdf");
});

it('dokument vznikne: konzument pošle jeden render, PDF ze snímku verze je soubor dokumentu a člen firmy ho stáhne', function () {
    DocumentDrafts::withDocumentDetails($this->company);
    $name = $this->company->name;
    $photo = ($this->file)(FileFixtures::png('a'));
    $id = ($this->create)([
        ['type' => 'heading', 'slots' => ['text' => 'Záruka', 'level' => 1]],
        ['type' => 'photos', 'slots' => ['file_ids' => [$photo]]],
        ['type' => 'photos', 'slots' => ['file_ids' => [$photo]]],
    ], ['customer', 'company']);
    ($this->sql)("update companies set name = 'Přejmenováno' where id = ?", [$this->company->id]);
    ($this->get)($id)->assertNotFound();

    $jobs = ($this->pushed)();
    expect(array_map(fn (RenderPaperPdf $job) => [$job->companyId, $job->paperId, $job->number], $jobs))->toBe([[$this->company->id, $id, 1]]);
    app()->call([$jobs[0], 'handle']);

    $state = ($this->state)();
    $source = $this->fake->rendered[0];
    expect($this->fake->rendered)->toHaveCount(1)
        ->and($source->template)->toBe(resource_path('typst/paper'))
        ->and($source->createdAt->format(DATE_ATOM))->toBe('2026-12-12T15:30:00+00:00')
        ->and($source->data)->toEqual([
            'title' => 'Záruční list', 'date' => "12.\u{00A0}12.\u{00A0}2026",
            'company' => ['name' => $name, 'street' => 'Dlouhá 12', 'city' => "110\u{00A0}00 Praha", 'country' => null, 'ico' => '12345678', 'dic' => 'CZ12345678'],
            'customer' => ['name' => 'Jana Nováková', 'street' => '', 'city' => '', 'country' => null, 'ico' => null, 'dic' => null],
            'blocks' => [
                ['type' => 'heading', 'slots' => ['text' => 'Záruka', 'level' => 1]],
                ['type' => 'photos', 'slots' => ['file_ids' => [$photo]]],
                ['type' => 'photos', 'slots' => ['file_ids' => [$photo]]],
            ],
            'images' => [$photo => ['file' => 'photo-01.png', 'note' => null]],
            'signatures' => [['caption' => 'Podpis zhotovitele', 'name' => $name], ['caption' => 'Podpis zákazníka', 'name' => 'Jana Nováková']],
        ])
        ->and($source->attachments)->toBe(['photo-01.png' => FileFixtures::png('a')])
        ->and($state['renders'])->toHaveCount(1)
        ->and($state['renders'][0])->toMatchArray(['format' => 'pdf', 'renderer_version' => 'fake', 'template_version' => $source->templateVersion()])
        ->and($state['pdfs'])->toBe([['id' => $state['renders'][0]['file_id'], 'subject_type' => 'paper', 'subject_id' => $id]])
        ->and($state['events'])->toEqual([['paper.pdf_rendered', $id, [
            'job_id' => $this->job, 'person_id' => null, 'number' => 1, 'file_id' => $state['renders'][0]['file_id'], 'render_id' => $state['renders'][0]['id'],
        ]]])
        ->and(($this->pushed)())->toBe([]);
    $response = ($this->get)($id)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', "inline; filename=dokument-{$id}.pdf");
    expect(hash('sha256', $response->streamedContent()))->toBe($state['renders'][0]['sha256']);
});

it('úprava: staré PDF se už nevydá, nová verze má vlastní a render nahrazené verze se přeskočí', function () {
    $id = ($this->create)(onJob: false);
    ($this->render)($id);
    ($this->get)($id)->assertOk();

    ($this->edit)($id, 1, 'Záruka');
    ($this->get)($id)->assertNotFound();
    ($this->edit)($id, 2, 'Záruka na obklad');
    expect(array_map(fn (RenderPaperPdf $job) => $job->number, ($this->pushed)()))->toBe([1, 2, 3]);
    ($this->render)($id, 2);
    expect($this->fake->rendered)->toHaveCount(1);
    ($this->render)($id, 3);

    $renders = ($this->state)()['renders'];
    $response = ($this->get)($id)->assertOk();
    expect($renders)->toHaveCount(2)->and($this->fake->rendered[1]->data['title'])->toBe('Záruka na obklad')
        ->and(hash('sha256', $response->streamedContent()))->toBe(hash('sha256', $this->fake->render($this->fake->rendered[1])));
});

it('opakovaný job nic nezdvojí a zahozený dokument se nerenderuje ani nevydá', function () {
    $id = ($this->create)();
    ($this->render)($id);
    $first = ($this->state)();
    ($this->render)($id);
    expect(($this->state)())->toBe($first)->and($this->fake->rendered)->toHaveCount(1);

    $discarded = ($this->create)();
    foreach ([$id, $discarded] as $paper) {
        expect(CompanyActions::run($this->company, new DiscardPaper($paper, 1), actor: $this->tradesman)->ok())->toBeTrue();
    }
    ($this->render)($discarded);
    (new RenderPaperPdf($this->company->id, $discarded, 1))->failed(null);
    $response = ($this->get)($id)->assertStatus(422)->assertJson(['code' => RenderedPaperPdf::GONE, 'message' => RenderedPaperPdf::GONE_NOTICE]);
    ApiContract::matches($response, 'get', '/companies/{company}/papers/{paper}/pdf');
    expect($this->fake->rendered)->toHaveCount(1)->and(($this->state)()['notices'])->toBe(0);
});

it('fotku, kterou PDF vložit neumí nebo už není, nahradí poznámka; fotka čekající na kontrolu virů render odloží', function () {
    $good = ($this->file)(FileFixtures::png('a'));
    $other = ($this->file)('%PDF-1.7 místo fotky');
    $gone = ($this->file)(FileFixtures::png('pryč'));
    $id = ($this->create)([['type' => 'photos', 'slots' => ['file_ids' => [$other, $good, $gone]]]]);
    ($this->sql)('delete from files where id = ?', [$gone]);

    ($this->render)($id);

    expect($this->fake->rendered[0]->data['images'])->toEqual([
        $other => ['file' => null, 'note' => 'Fotku č. 1 se nepodařilo vložit do PDF: je ve formátu, který PDF neumí zobrazit.'],
        $good => ['file' => 'photo-02.png', 'note' => null],
        $gone => ['file' => null, 'note' => 'Fotku č. 3 se nepodařilo vložit do PDF.'],
    ])->and(array_keys($this->fake->rendered[0]->attachments))->toBe(['photo-02.png']);

    $pending = app(Files::class)->storeIncoming($this->system, FileFixtures::stream(FileFixtures::png('čeká')), 'job', $this->job, 'communication');
    $waiting = ($this->create)([['type' => 'photos', 'slots' => ['file_ids' => [$pending]]]]);
    expect(fn () => ($this->render)($waiting))->toThrow(RenderFailed::class, 'ještě čeká na kontrolu virů')
        ->and(($this->state)()['renders'])->toHaveCount(1);
});

it('pokusy došly: log, jedna událost a jedno oznámení u zakázky na verzi, čtení PDF to řekne; hotové PDF nedostane nic', function () {
    $id = ($this->create)();
    $this->fake->fails = true;
    $job = new RenderPaperPdf($this->company->id, $id, 1);
    Log::spy();

    expect(fn () => app()->call([$job, 'handle']))->toThrow(RenderFailed::class);
    $job->failed(new RenderFailed('Render PDF selhal (fake).'));
    $job->failed(new RenderFailed('Render PDF selhal (fake).'));

    $failed = fn (int $number) => ['paper.pdf_render_failed', $id, ['job_id' => $this->job, 'person_id' => null, 'number' => $number, 'attempts' => 1, 'exception' => 'render_failed', 'format' => 'pdf']];
    expect(($this->state)()['events'])->toEqual([$failed(1)])->and(($this->state)()['notices'])->toBe(1);
    $response = ($this->get)($id)->assertStatus(422)->assertJson(['code' => RenderedPaperPdf::failedCode('pdf'), 'message' => RenderPaperPdf::NOTICE]);
    ApiContract::matches($response, 'get', '/companies/{company}/papers/{paper}/pdf');
    Log::shouldHaveReceived('error')->with('Soubor dokumentu nevznikl ani po všech pokusech.', [
        'company_id' => $this->company->id, 'paper_id' => $id, 'format' => 'pdf', 'attempts' => 1, 'exception' => RenderFailed::class,
    ])->twice();

    ($this->edit)($id, 1, 'Záruka');
    $second = new RenderPaperPdf($this->company->id, $id, 2);
    $second->failed(new RenderFailed('Render PDF selhal (fake).'));
    expect(($this->state)()['events'])->toEqual([$failed(1), $failed(2)]);
    ($this->edit)($id, 2, 'Záruka na obklad');
    $this->fake->fails = false;
    ($this->render)($id, 3);
    (new RenderPaperPdf($this->company->id, $id, 3))->failed(null);
    expect(array_column(($this->state)()['events'], 0))->toBe(['paper.pdf_render_failed', 'paper.pdf_render_failed', 'paper.pdf_rendered'])
        ->and(($this->state)()['notices'])->toBe(2);
    ($this->get)($id)->assertOk();
    // Word (#2287) téže verze má vlastní selhání, hotové ani neúspěšné PDF ho nezakryje.
    foreach ([3, 3, 1] as $number) {
        (new RenderPaperPdf($this->company->id, $id, $number, 'docx'))->failed(null);
    }
    expect(array_map(fn (array $event) => $event[2]['format'] ?? null, ($this->state)()['events']))->toBe(['pdf', 'pdf', null, 'docx', 'docx']);
    expect(($this->state)()['notices'])->toBe(3);
});

it('selhání starší verze, kterou už nahradila nová, řemeslníkovi nic neřekne; bez zakázky a bez místnosti taky ne', function () {
    $old = ($this->create)();
    ($this->edit)($old, 1, 'Záruka');
    (new RenderPaperPdf($this->company->id, $old, 1))->failed(new RenderFailed('Render PDF selhal (fake).'));
    ($this->get)($old)->assertNotFound();

    $personal = ($this->create)(onJob: false);
    (new RenderPaperPdf($this->company->id, $personal, 1))->failed(new RenderFailed('Render PDF selhal (fake).'));

    expect(($this->state)()['notices'])->toBe(0);
    ($this->get)($personal)->assertStatus(422);
});

it('selhal jen Word: PDF se dál jen připravuje a nový pokus o něj nevznikne, oznámení je o Wordu; pozdější selhání PDF se zapíše a oznámí', function () {
    $id = ($this->create)();
    $boom = new RenderFailed('Render selhal (fake).');
    $notices = fn (): array => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->pluck('payload')
        ->map(fn (string $payload) => json_decode($payload, true)['text'])->all());
    $formats = fn () => array_map(fn (array $event) => $event[2]['format'], ($this->state)()['events']);

    (new RenderPaperPdf($this->company->id, $id, 1, 'docx'))->failed($boom);

    ($this->get)($id)->assertNotFound();
    expect($formats())->toBe(['docx'])->and($notices())->toBe([WordFormat::NOTICE])
        ->and(CompanyContext::run($this->company->id, fn () => RenderPaperPdf::retryFailed($this->company->id, $id, 'retry')))->toBeFalse();

    (new RenderPaperPdf($this->company->id, $id, 1))->failed($boom);

    ($this->get)($id)->assertStatus(422);
    expect($formats())->toBe(['docx', 'pdf'])->and($notices())->toEqualCanonicalizing([WordFormat::NOTICE, RenderPaperPdf::NOTICE]);
});

it('dokument bez zakázky u člověka s místností: oznámení jde jednou do jeho místnosti', function () {
    $room = Rooms::sms($this->company, '+420602555111')->roomId;
    $job = new RenderPaperPdf($this->company->id, ($this->create)(onJob: false), 1);

    $job->failed(new RenderFailed('Render PDF selhal (fake).'));
    $job->failed(new RenderFailed('Render PDF selhal (fake).'));

    $notices = CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('type', 'notice')
        ->get(['subject_type', 'subject_id'])->map(fn ($row) => [$row->subject_type, $row->subject_id])->all());
    expect($notices)->toBe([['room', $room]]);
});

it('nový pokus na žádost řemeslníka pošle render znovu a po dalším selhání oznámí znovu; opakování téže úlohy ne', function () {
    $id = ($this->create)();
    $boom = new RenderFailed('Render PDF selhal (fake).');
    (new RenderPaperPdf($this->company->id, $id, 1))->failed($boom);
    ($this->pushed)();
    /** Volání `draft_paper` v novém tahu; vrátí text výsledku a rendery, které přibyly ve frontě. */
    $ask = function (int $index, array $input) use ($id): array {
        $turn = new AssistantTurn((string) Str::uuid7(), $this->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, (string) $this->tradesman->id, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
        $before = count(Queue::pushed(RenderPaperPdf::class));
        $run = new ToolRun($turn, TurnKey::call($turn->id, 1, $index), Actor::assistantFor($turn->companyId, (string) $this->tradesman->id));
        $call = new ToolCall("call_retry_{$index}", DraftPaperTool::NAME, (string) json_encode(['paper_id' => $id, ...$input]));

        return [app(DraftPaperTool::class)->run($call, $run)->text, array_slice(Queue::pushed(RenderPaperPdf::class)->all(), $before)];
    };

    [$text, $jobs] = $ask(0, []);
    expect($text)->toEndWith(DraftPaperTool::UNCHANGED.PaperPdfRetry::SAID)->and($jobs)->toHaveCount(1)->and($jobs[0]->number)->toBe(1);
    $jobs[0]->failed($boom);
    $jobs[0]->failed($boom);
    expect(($this->state)()['notices'])->toBe(2)->and(($this->state)()['events'])->toHaveCount(1);

    [$text, $jobs] = $ask(1, ['title' => 'Záruční list']);
    expect($text)->toEndWith(DraftPaperTool::UNCHANGED.PaperPdfRetry::SAID)->and($jobs)->toHaveCount(1);
    app()->call([$jobs[0], 'handle']);
    ($this->get)($id)->assertOk();

    [$text, $jobs] = $ask(2, []);
    expect($text)->toEndWith(DraftPaperTool::NOTHING)->and($jobs)->toBe([]);
});

it('render zapíše jen systém a jen soubor tohoto dokumentu se sedícím otiskem; druhý zápis vrátí první', function () {
    $id = ($this->create)();
    $own = ($this->file)('%PDF-ruční', 'paper', $id);
    $foreign = ($this->file)('%PDF-ruční', 'paper', ($this->create)());
    $record = fn (string $file, string $sha, ?Actor $actor = null, string $template = 'a') => app(Actions::class)
        ->run($actor ?? $this->system, new RecordPaperRender($id, 1, $file, hash('sha256', $sha), str_repeat($template, 64), 'fake'));

    expect($record($own, '%PDF-jiné')->rejectionCode(''))->toBe('render_file_mismatch')
        ->and($record($foreign, '%PDF-ruční')->rejectionCode(''))->toBe('render_file_mismatch')
        ->and($record($own, '%PDF-ruční', $this->tradesman)->rejectionCode(''))->toBe('system_required')
        ->and(($this->state)()['renders'])->toBe([]);

    $first = $record($own, '%PDF-ruční')->data;
    expect($first['file_id'])->toBe($own)->and($record($own, '%PDF-ruční', template: 'b')->data)->toBe($first)
        ->and(($this->state)()['renders'])->toHaveCount(1)->and(($this->state)()['events'])->toHaveCount(1);
});

it('dokument, který během renderu smazal výmaz člověka, PDF nedostane a selhání nic nezapíše', function () {
    $id = ($this->create)();
    $file = ($this->file)('%PDF-ruční', 'paper', $id);
    // Totéž, co dělá krok výmazu (#2297): smaže verze a dokument.
    ($this->sql)('delete from paper_versions where paper_id = ?', [$id]);
    ($this->sql)('delete from papers where id = ?', [$id]);

    $result = app(Actions::class)->run($this->system, new RecordPaperRender($id, 1, $file, hash('sha256', '%PDF-ruční'), str_repeat('a', 64), 'fake'));
    ($this->render)($id);
    (new RenderPaperPdf($this->company->id, $id, 1))->failed(null);

    expect($result->rejectionCode(''))->toBe('person_erased')
        ->and(fn () => ($this->file)('%PDF-po výmazu', 'paper', $id))->toThrow(RejectedMissingAggregate::class)
        ->and($this->fake->rendered)->toBe([])->and(($this->state)()['events'])->toBe([])->and(($this->state)()['notices'])->toBe(0);
    ($this->get)($id)->assertStatus(422)->assertJson(['code' => RenderedPaperPdf::GONE]);
});

it('řádek renderu nejde změnit; s dokumentem zmizí a soubor pak jde smazat, u zamčeného dokumentu nezmizí nic', function () {
    $id = ($this->create)();
    ($this->render)($id);
    $file = ($this->state)()['renders'][0]['file_id'];
    $mayDelete = fn (): bool => CompanyContext::run($this->company->id, fn () => (new PaperPdfRetention)->mayDelete($file));
    $locked = ($this->create)();
    ($this->render)($locked);
    ($this->sql)('update papers set locked_at = now() where id = ?', [$locked]);

    expect($mayDelete())->toBeFalse()
        ->and(fn () => app(Files::class)->delete($this->system, $file))->toThrow(FileRejected::class)
        // Jen řádek nezamčeného dokumentu: u zamčeného by změnu odmítla i druhá podmínka triggeru.
        ->and(fn () => ($this->sql)("update paper_renders set renderer_version = 'x' where file_id = ?", [$file]))->toThrow(QueryException::class, 'paper_render_is_immutable')
        ->and(fn () => ($this->sql)('delete from paper_renders'))->toThrow(QueryException::class, 'locked_paper_render_is_immutable')
        ->and(fn () => ($this->sql)('delete from paper_versions where paper_id = ?', [$locked]))->toThrow(QueryException::class, 'locked_paper_version_is_immutable')
        ->and(($this->state)()['renders'])->toHaveCount(2);

    ($this->sql)('delete from paper_versions where paper_id = ?', [$id]);
    // Výmaz smaže i dokument sám; soubor bez něj už nemá zakázku ani zákazníka a smazat jde.
    ($this->sql)('delete from papers where id = ?', [$id]);
    $owner = CompanyContext::run($this->company->id, fn () => [(new PaperSubject)->jobId($id), (new PaperSubject)->customerId($id)]);
    expect(($this->state)()['renders'])->toHaveCount(1)->and($mayDelete())->toBeTrue()->and($owner)->toBe([null, null]);
    app(Files::class)->delete($this->system, $file);
    expect(array_column(($this->state)()['pdfs'], 'subject_id'))->toBe([$locked]);
});

it('cizí firma, cizí dokument a dokument bez PDF jsou stejná 404 a řádek renderu cizí firma nevidí', function () {
    $id = ($this->create)();
    $notFound = fn (TestResponse $response) => ApiContract::matches($response->assertNotFound(), 'get', '/companies/{company}/papers/{paper}/pdf');
    $notFound(($this->get)($id));
    ($this->render)($id);
    ['token' => $stranger, 'company' => $other] = CompanyDetailsApi::owner($this);

    $notFound(($this->get)($id, $stranger));
    $notFound($this->withToken($stranger)->withHeader('Accept', 'application/json')->get("/api/companies/{$other}/papers/{$id}/pdf"));
    $notFound(($this->get)('0193a0b4-0000-7000-8000-000000000000'));
    expect(CompanyContext::run($other, fn () => DB::table('paper_renders')->count()))->toBe(0);
    ($this->get)($id)->assertOk();
    // Zahozený dokument řekne „už tu není“ jen své firmě; cizí se o něm nedozví.
    expect(CompanyActions::run($this->company, new DiscardPaper($id, 1), actor: $this->tradesman)->ok())->toBeTrue();
    $notFound($this->withToken($stranger)->withHeader('Accept', 'application/json')->get("/api/companies/{$other}/papers/{$id}/pdf"));
    ($this->get)($id)->assertStatus(422);
});

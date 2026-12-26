<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Documents\Isdoc\IsdocWriter;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Exports\Actions\BeginExport;
use App\Domain\Exports\Actions\FinishExport;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Parts\Documents\DocumentsPart;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\ExportParts;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\People\Actions\ErasePerson;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Actions\InsertRow;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Jobs;

uses(CleanDatabase::class);

/*
 * Export dat firmy (#71, tabulka testů ticketu): od požadavku přes úlohu po stažený ZIP. Render PDF je fake a běží
 * jobem z konzumenta `document.issued`, úlohu exportu pouští test sám.
 */

beforeEach(function () {
    // Archivy má každý test ve své složce: části sady běží souběžně nad sdíleným úložištěm souborů.
    $this->objects = config('files.root');
    config(['files.root' => sys_get_temp_dir().'/company-export-'.Str::uuid7()]);
    Queue::fake([RenderDocumentPdf::class, ScanFileObject::class, BuildExport::class]);
    // Jen doklady: záznamy firmy jako JSON zkouší `RecordsExportTest`.
    exportOnly(app(DocumentsPart::class));
    ['token' => $this->token, 'company' => $this->companyId, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($this->companyId);
    $this->base = "/api/companies/{$this->companyId}/exports";
    $this->render = function (): void {
        test()->artisan('events:work', ['--once' => true])->assertSuccessful();
        foreach (Queue::pushed(RenderDocumentPdf::class) as $job) {
            app()->call([$job, 'handle']);
        }
    };
    $this->start = fn (): TestResponse => $this->withToken($this->token)->postJson($this->base, [], IdempotencyKey::header());
    $this->show = fn (string $export): TestResponse => $this->withToken($this->token)->getJson("{$this->base}/{$export}");
    /** Úloha exportu, jak ji pustí worker v pokusu `$attempt`. */
    $this->build = function (string $export, int $attempt = 1): void {
        $job = new BuildExport($this->companyId, $export);
        $fake = new FakeJob;
        $fake->attempts = $attempt;
        app()->call([$job->setJob($fake), 'handle']);
    };
    /** Hotový export: jeho stav z API. */
    $this->ready = function (): TestResponse {
        $id = ($this->start)()->assertOk()->json('id');
        ($this->build)($id);

        return ($this->show)($id)->assertOk()->assertJsonPath('state', 'ready');
    };
    /** @return array<string, string> jméno => obsah staženého archivu */
    $this->entries = function (string $url): array {
        $response = $this->withToken($this->token)->get($url)->assertOk();
        $zip = new ZipArchive;
        expect($zip->open($response->baseResponse->getFile()->getPathname(), ZipArchive::CHECKCONS))->toBeTrue();
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        ksort($entries);

        return $entries;
    };
});

afterEach(fn () => File::deleteDirectory(config('files.root')));

/** Registr s částmi `$parts` místo skutečných. */
function exportOnly(ExportPart ...$parts): void
{
    app()->instance(ExportParts::class, new ExportParts($parts));
}

/** Část, která nejdřív zapíše jeden soubor a pak selže. */
function brokenPart(): ExportPart
{
    return new class implements ExportPart
    {
        public function name(): string
        {
            return 'broken';
        }

        public function title(): string
        {
            return 'Rozbitá část';
        }

        public function write(Actor $system, ExportArchive $archive): void
        {
            $archive->addText('broken/first.txt', 'první');
            throw new RuntimeException('Úložiště neodpovídá.');
        }
    };
}

it('firma s fakturou a dobropisem: ZIP s dvěma PDF a dvěma ISDOC, koncept v něm není', function () {
    $invoice = CreditNotes::invoice($this->company);
    $credit = CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);
    DocumentDrafts::create($this->company);
    ($this->render)();

    $export = ($this->ready)()->assertJsonPath('missing', 0);
    ApiContract::matches($export, 'get', '/companies/{company}/exports/{export}');
    $entries = ($this->entries)($export->json('download_url'));

    $names = array_keys($entries);
    expect($names)->toHaveCount(4)
        ->and($names[0])->toMatch('~^documents/[0-9]{10}\.isdoc$~')->and($names[1])->toMatch('~^documents/[0-9]{10}\.pdf$~')
        ->and($names[2])->toMatch('~^documents/D[0-9]{10}\.isdoc$~')->and($names[3])->toMatch('~^documents/D[0-9]{10}\.pdf$~');
    $isdoc = CompanyContext::run($this->companyId, fn () => IsdocWriter::write(DocumentDrafts::load($this->company, $invoice)));
    $sha = CompanyContext::run($this->companyId, fn () => DB::table('document_renders')->where('document_id', $invoice)->value('sha256'));
    expect($entries[$names[0]])->toBe($isdoc)->and(hash('sha256', $entries[$names[1]]))->toBe($sha);
});

it('odpověď se staženým archivem je příloha ZIP, kterou nikdo neuloží do cache', function () {
    $this->travelTo('2027-03-01 23:30:00');
    $response = $this->withToken($this->token)->get(($this->ready)()->json('download_url'))->assertOk();

    // Den je v pásmu firmy (Europe/Prague), ne v UTC.
    $response->assertHeader('Content-Type', 'application/zip')->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Disposition', 'attachment; filename=export-2027-03-02.zip');
    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')->not->toContain('public');
});

it('druhý požadavek během běhu vrátí stejný export a úloha je jedna; po dokončení vznikne nový', function () {
    $first = ($this->start)()->assertOk()->assertJsonPath('state', 'preparing')->assertJsonPath('download_url', null);
    ApiContract::matches($first, 'post', '/companies/{company}/exports');
    $second = ($this->start)()->assertOk();

    expect($second->json('id'))->toBe($first->json('id'));
    Queue::assertPushed(BuildExport::class, 1);
    // Vlastní fronta (#1622): export nečeká ve frontě `default` se zprávami zákazníkům a push.
    Queue::assertPushedOn('exports', BuildExport::class);

    ($this->build)($first->json('id'));
    expect(($this->start)()->assertOk()->json('id'))->not->toBe($first->json('id'));
    Queue::assertPushed(BuildExport::class, 2);
});

it('ztracená úloha neblokuje další export a její pozdní běh nic nezveřejní', function (bool $begun, int $hours) {
    $lost = ($this->start)()->json('id');
    if ($begun) {
        // Čekání ve frontě se do lhůty skládání nepočítá.
        $this->travel(20)->hours();
        ($this->show)($lost)->assertJsonPath('state', 'preparing');
        expect(CompanyActions::run($this->company, new BeginExport($lost))->ok())->toBeTrue();
    }
    $this->travel($hours * 60 - 1)->minutes();
    ($this->show)($lost)->assertJsonPath('state', 'preparing');
    expect(($this->start)()->json('id'))->toBe($lost);
    $this->travel(2)->minutes();
    // Aplikace to pozná hned, ne až po další žádosti; jinak by „nové nezaloží“ platilo napořád.
    ($this->show)($lost)->assertJsonPath('state', 'failed')->assertJsonPath('download_url', null);
    $this->withToken($this->token)->getJson($this->base)->assertOk()->assertJsonPath('latest.state', 'failed');

    expect(($this->start)()->json('id'))->not->toBe($lost);
    // Neúspěšný se už neskládá: vadná část by úlohu shodila.
    exportOnly(brokenPart());
    ($this->build)($lost);
    ($this->show)($lost)->assertJsonPath('state', 'failed')->assertJsonPath('download_url', null);
    expect(app(ArchiveStore::class)->find($this->companyId, $lost))->toBeNull();
})->with([
    'spadla při skládání' => [true, CompanyExport::STUCK_AFTER_HOURS],
    'nikdy nezačala' => [false, CompanyExport::QUEUED_AT_MOST_HOURS],
]);

it('export, který ve frontě čekal déle než lhůtu skládání, se složí; každý pokus lhůtu začne znovu', function () {
    $id = ($this->start)()->json('id');
    $this->travel(CompanyExport::STUCK_AFTER_HOURS + 1)->hours();
    $started = fn (): ?string => CompanyContext::run($this->companyId, fn () => CompanyExport::query()->findOrFail($id)->started_at?->toIso8601String());
    $version = fn (): int => CompanyContext::run($this->companyId, fn () => CompanyExport::query()->findOrFail($id)->version);
    $queued = $version();
    exportOnly(brokenPart());

    expect(fn () => ($this->build)($id))->toThrow(RuntimeException::class);
    // Na verzi stojí spuštění, které export mezitím přečetlo jako zaseknutý.
    expect($version())->toBeGreaterThan($queued);
    $first = $started();
    $this->travel(5)->minutes();
    ($this->build)($id, 3);

    expect($first)->not->toBeNull()->and($started())->toBeGreaterThan($first);
    ($this->show)($id)->assertJsonPath('state', 'ready');
});

it('začátek skládání zapisuje jen systém', function () {
    $id = ($this->start)()->json('id');

    $result = CompanyActions::run($this->company, new BeginExport($id), actor: Actor::tradesman($this->companyId, $this->user->id));

    expect($result->ok())->toBeFalse();
    ($this->show)($id)->assertJsonPath('state', 'preparing');
});

it('export, který doběhne ve chvíli druhého požadavku, se vrátí místo chyby', function () {
    $first = ($this->start)()->json('id');
    $finished = false;
    DB::listen(function (QueryExecuted $query) use ($first, &$finished): void {
        if (! $finished && str_starts_with($query->sql, 'insert into "company_exports"')) {
            $finished = true;
            DB::connection(Connections::OWNER)->table('company_exports')->where('id', $first)->update(['state' => CompanyExport::FAILED]);
        }
    });

    ($this->start)()->assertOk()->assertJsonPath('id', $first);
    expect($finished)->toBeTrue();
});

it('export, který úloha začne skládat ve chvíli druhého požadavku, běží dál', function () {
    $waiting = ($this->start)()->json('id');
    $this->travel(CompanyExport::QUEUED_AT_MOST_HOURS + 1)->hours();
    $begun = false;
    DB::listen(function (QueryExecuted $query) use ($waiting, &$begun): void {
        // Spuštění už čekající export přečetlo jako zaseknutý, ale ještě ho neoznačilo.
        if (! $begun && str_starts_with($query->sql, 'select * from "company_exports"') && str_contains($query->sql, 'order by "id" asc')) {
            $begun = true;
            DB::connection(Connections::OWNER)->table('company_exports')->where('id', $waiting)
                ->update(['started_at' => now(), 'version' => DB::raw('version + 1')]);
        }
    });

    ($this->start)()->assertOk()->assertJsonPath('id', $waiting)->assertJsonPath('state', 'preparing');
    expect($begun)->toBeTrue();
    Queue::assertPushed(BuildExport::class, 1);
});

it('odkaz jde stáhnout do 24 hodin, pak je 410 s důvodem a úklid archiv smaže', function () {
    $this->travelTo('2027-03-01 10:00:00');
    $export = ($this->ready)();
    $url = $export->json('download_url');
    $id = $export->json('id');

    $this->travelTo('2027-03-02 09:59:59');
    $this->artisan('exports:clean')->assertSuccessful();
    // Lhůta zaseknutí se hotového exportu netýká (#1622).
    ($this->show)($id)->assertJsonPath('state', 'ready');
    $this->withToken($this->token)->get($url)->assertOk();

    $this->travelTo('2027-03-02 10:00:00');
    $gone = $this->withToken($this->token)->getJson($url)->assertStatus(410)
        ->assertExactJson(['code' => 'export_expired', 'message' => 'Tenhle odkaz už neplatí. V aplikaci najdeš novější data, nebo si je připrav znovu.']);
    ApiContract::matches($gone, 'get', '/companies/{company}/exports/{export}/archive');
    ($this->show)($id)->assertJsonPath('state', 'expired')->assertJsonPath('download_url', null);

    $this->artisan('exports:clean')->assertSuccessful();
    expect(app(ArchiveStore::class)->find($this->companyId, $id))->toBeNull();
    $this->withToken($this->token)->getJson($url)->assertStatus(410);
});

it('nový hotový export nahradí starší: ten už stáhnout nejde a archiv zmizí; dokud se nový skládá nebo selže, starší platí', function () {
    $old = ($this->ready)();
    $download = fn (): TestResponse => $this->withToken($this->token)->getJson($old->json('download_url'));

    $failed = ($this->start)()->json('id');
    $download()->assertOk();
    (new BuildExport($this->companyId, $failed))->failed(new RuntimeException('disk'));
    $download()->assertOk();

    $new = ($this->ready)();

    $download()->assertStatus(410);
    ($this->show)($old->json('id'))->assertJsonPath('state', 'expired')->assertJsonPath('download_url', null);
    expect(app(ArchiveStore::class)->find($this->companyId, $old->json('id')))->toBeNull();
    $this->withToken($this->token)->get($new->json('download_url'))->assertOk();
});

it('hotový export všech dat nechá platit balík pro účetní', function () {
    $pack = (string) Str::uuid7();
    $row = ['id' => $pack, 'company_id' => $this->companyId, 'kind' => 'accountant_pack', 'month' => '2027-02-01', 'requested_by' => $this->user->id,
        'state' => 'ready', 'ready_at' => now(), 'expires_at' => now()->addDays(14), 'created_at' => now(), 'updated_at' => now()];
    expect(CompanyActions::run($this->company, new InsertRow('company_exports', $row))->ok())->toBeTrue();

    ($this->ready)();

    expect(CompanyContext::run($this->companyId, fn () => CompanyExport::query()->findOrFail($pack)->downloadable()))->toBeTrue();
});

it('vypršený čas pokusu je rovnou neúspěch, frontu exportů nedrží dalšími pokusy', function () {
    expect((new BuildExport($this->companyId, (string) Str::uuid7()))->failOnTimeout)->toBeTrue();
});

it('cizí firma dostane 404 na stav i archiv, nepřihlášený 401', function () {
    $export = ($this->ready)();
    $id = $export->json('id');
    $url = $export->json('download_url');
    ['token' => $other, 'company' => $otherCompany] = CompanyDetailsApi::owner($this);

    foreach (["{$this->base}/{$id}", "/api/companies/{$otherCompany}/exports/{$id}", $url, str_replace($this->companyId, $otherCompany, $url)] as $foreign) {
        $this->withToken($other)->getJson($foreign)->assertNotFound();
    }
    $this->withToken($other)->postJson($this->base, [], IdempotencyKey::header())->assertNotFound();
    $this->withToken($other)->getJson("/api/companies/{$otherCompany}/exports")->assertOk()->assertExactJson(['latest' => null]);
    $this->withoutToken()->getJson($url)->assertUnauthorized();
});

it('archiv bez podpisu, s cizím podpisem nebo posunutou platností je 404', function () {
    $url = ($this->ready)()->json('download_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $path = strtok($url, '?');

    foreach ([[], ['expires' => $query['expires']], ['expires' => (int) $query['expires'] + 3600, 'signature' => $query['signature']],
        ['expires' => $query['expires'], 'signature' => str_repeat('0', 64)]] as $tampered) {
        $this->withToken($this->token)->getJson($path.'?'.http_build_query($tampered))->assertNotFound();
    }
    $this->withToken($this->token)->get($url)->assertOk();
});

it('poslední export firmy: napřed žádný, pak ten nejnovější', function () {
    $this->withToken($this->token)->getJson($this->base)->assertOk()->assertExactJson(['latest' => null]);
    ($this->ready)();
    $newest = ($this->start)()->json('id');

    $latest = $this->withToken($this->token)->getJson($this->base)->assertOk()->assertJsonPath('latest.id', $newest);
    ApiContract::matches($latest, 'get', '/companies/{company}/exports');
});

it('vystavený doklad vymazaného zákazníka v exportu zůstává i s odběratelem', function () {
    $job = DocumentDrafts::load($this->company, CreditNotes::invoice($this->company))->job_id;
    ($this->render)();
    $erased = CompanyActions::run($this->company, new ErasePerson(Jobs::load($this->company, $job)->customer_person_id), actor: Actor::tradesman($this->companyId, $this->user->id));
    expect($erased->ok())->toBeTrue((string) $erased->reason);

    $entries = ($this->entries)(($this->ready)()->assertJsonPath('missing', 0)->json('download_url'));

    expect(preg_grep('~^documents/[0-9]{10}\.(isdoc|pdf)$~', array_keys($entries)))->toHaveCount(2)
        ->and(implode('', array_filter($entries, fn (string $name) => str_ends_with($name, '.isdoc'), ARRAY_FILTER_USE_KEY)))->toContain('Jan Novák');
});

it('doklad bez PDF export nezastaví: ISDOC v něm je a PDF vyjmenuje missing.txt', function (Closure $lose) {
    $invoice = CreditNotes::invoice($this->company);
    $lose($this, $invoice);

    $export = ($this->ready)()->assertJsonPath('missing', 1);
    $entries = ($this->entries)($export->json('download_url'));

    expect($entries)->toHaveCount(2)->toHaveKey('missing.txt')
        ->and(array_keys($entries)[0])->toMatch('~^documents/[0-9]{10}\.isdoc$~')
        ->and($entries['missing.txt'])->toMatch('~documents/[0-9]{10}\.pdf: '.preg_quote(DocumentsPart::PDF_MISSING, '~').'~');
})->with([
    'ještě se nevyrenderovalo' => [fn () => null],
    'obsah v úložišti chybí' => [function ($test): void {
        ($test->render)();
        $key = DB::connection(Connections::OWNER)->table('file_objects')->value('storage_key');
        $files = array_filter(File::allFiles($test->objects), fn ($file) => str_contains($file->getPathname(), (string) $key));
        expect($files)->not->toBe([]);
        File::delete(array_map(fn ($file) => $file->getPathname(), $files));
    }],
]);

it('vadný doklad uprostřed ostatní nezdrží: jsou v archivu celé a jeho chybějící části vyjmenuje missing.txt', function (string $damage, array $lost) {
    [$first, $broken, $last] = array_map(fn () => CreditNotes::invoice($this->company), range(1, 3));
    ($this->render)();
    [$firstNo, $brokenNo, $lastNo] = CompanyContext::run($this->companyId, fn () => array_map(
        fn (string $id) => IssuedPayment::numberOf(DocumentDrafts::load($this->company, $id)), [$first, $broken, $last],
    ));
    DB::connection(Connections::OWNER)->transaction(function ($owner) use ($damage, $broken): void {
        $owner->statement('set local session_replication_role = replica');
        expect($owner->update("update documents set {$damage} where id = ?", [$broken]))->toBe(1);
    });

    $entries = ($this->entries)(($this->ready)()->assertJsonPath('missing', count($lost))->json('download_url'));

    $kept = array_diff(['isdoc', 'pdf'], array_keys($lost));
    expect(array_keys($entries))->toEqualCanonicalizing([
        "documents/{$firstNo}.isdoc", "documents/{$firstNo}.pdf", "documents/{$lastNo}.isdoc", "documents/{$lastNo}.pdf", 'missing.txt',
        ...array_map(fn (string $type) => "documents/{$brokenNo}.{$type}", array_values($kept)),
    ]);
    foreach ($lost as $type => $reason) {
        expect($entries['missing.txt'])->toContain("documents/{$brokenNo}.{$type}: {$reason}");
    }
})->with([
    'součty bez položek: chybí jen ISDOC' => ["totals = totals - 'lines'", ['isdoc' => DocumentsPart::ISDOC_MISSING]],
    'účet dodavatele nesedí s IBAN: chybí obojí' => [
        "supplier_snapshot = jsonb_set(supplier_snapshot, '{bank_account,iban}', '\"CZ0000000000000000000000\"')",
        ['isdoc' => DocumentsPart::ISDOC_MISSING, 'pdf' => DocumentsPart::PDF_MISSING],
    ],
]);

it('firma bez dat dostane archiv, který to říká', function () {
    expect(($this->entries)(($this->ready)()->assertJsonPath('missing', 0)->json('download_url')))->toHaveKeys([ExportArchive::EMPTY_FILE])->toHaveCount(1);
});

it('selhání části úlohu zopakuje; po posledním pokusu vznikne archiv s výčtem', function () {
    exportOnly(brokenPart());
    $id = ($this->start)()->json('id');

    expect(fn () => ($this->build)($id, 1))->toThrow(RuntimeException::class);
    ($this->show)($id)->assertJsonPath('state', 'preparing');

    ($this->build)($id, 3);
    $export = ($this->show)($id)->assertJsonPath('state', 'ready')->assertJsonPath('missing', 1);
    $entries = ($this->entries)($export->json('download_url'));
    expect(array_keys($entries))->toBe(['broken/first.txt', 'missing.txt'])->and($entries['missing.txt'])->toContain('Rozbitá část');
});

it('když došly pokusy, je export neúspěšný, na disku nic nezůstane a jde požádat znovu', function () {
    exportOnly(brokenPart());
    $id = ($this->start)()->json('id');
    expect(fn () => ($this->build)($id, 1))->toThrow(RuntimeException::class);

    (new BuildExport($this->companyId, $id))->failed(new RuntimeException('disk'));

    ($this->show)($id)->assertJsonPath('state', 'failed')->assertJsonPath('expires_at', null)->assertJsonPath('download_url', null);
    expect(File::allFiles(config('files.root').'/exports'))->toBe([]);
    expect(($this->start)()->assertOk()->json('id'))->not->toBe($id);
});

it('výsledek exportu zapisuje jen systém', function () {
    $id = ($this->start)()->json('id');

    $result = app(Actions::class)->run(Actor::tradesman($this->companyId, $this->user->id), new FinishExport($id, now()->toImmutable()->addYear()));

    expect($result->ok())->toBeFalse();
    ($this->show)($id)->assertJsonPath('state', 'preparing');
});

it('export jiné firmy databáze nevydá a druhý připravovaný nepustí', function () {
    ($this->start)()->assertOk();
    ['company' => $other] = CompanyDetailsApi::owner($this);
    expect(CompanyContext::run($other, fn () => DB::table('company_exports')->count()))->toBe(0);

    $row = (array) DB::connection(Connections::OWNER)->table('company_exports')->first();
    expect(fn () => DB::connection(Connections::OWNER)->table('company_exports')->insert(['id' => (string) Str::uuid7()] + $row))
        ->toThrow(UniqueConstraintViolationException::class);
});

<?php

use App\Domain\Actions\Actor;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectMissing;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Scanning\MaintenanceWindow;
use App\Domain\Files\Scanning\Scanners\Fake\FakeScanner;
use App\Domain\Files\Scanning\ScannerUnavailable;
use App\Domain\Files\Scanning\VirusScanner;
use App\Domain\Files\ScanStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Files\FailingObjectStore;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\OfficeFixtures;
use Tests\Support\People;

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    [$this->company] = Companies::two();
    $user = Companies::user();
    Companies::addMember($this->company, $user);
    $this->reader = Actor::tradesman($this->company->id, $user->id);
    $this->person = People::create($this->company, 'Zákazník', '+420777123456');
    $this->store = fn (string $suffix = '', ?string $person = null) => app(Files::class)->storeIncoming(
        Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png($suffix)), 'person', $person ?? $this->person, 'communication',
    );
});

/** Stav kontroly obsahu a upozornění k souborům firmy (po zpracování logu událostí). */
function scanState(string $companyId): array
{
    test()->artisan('events:work', ['--once' => true])->assertSuccessful();

    return CompanyContext::run($companyId, fn () => [
        'scan' => DB::table('file_objects')->pluck('scan_status')->all(),
        'notices' => DB::table('proposals')->where('type', 'notice')->where('subject_type', 'file')->orderBy('subject_id')->pluck('payload', 'subject_id')
            ->map(fn (string $payload) => json_decode($payload, true)['text'])->all(),
    ]);
}

/** Job kontroly, který pro nový soubor pošle konzument `file.stored` (fronta je fake). */
function pushedScan(): ScanFileObject
{
    test()->artisan('events:work', ['--once' => true])->assertSuccessful();

    return Queue::pushed(ScanFileObject::class)->last();
}

function readable(Actor $reader, string $fileId): bool
{
    try {
        FileFixtures::contents(app(Files::class)->read($reader, $fileId));

        return true;
    } catch (ModelNotFoundException) {
        return false;
    }
}

function storedContent(string $companyId): ?string
{
    $key = CompanyContext::run($companyId, fn () => DB::table('file_objects')->value('storage_key'));
    try {
        return FileFixtures::contents(app(ObjectStore::class)->get((string) $key));
    } catch (ObjectMissing) {
        return null;
    }
}

it('EICAR se nikdy nezobrazí, obsah se smaže z disku a řemeslník dostane upozornění s názvem viru', function () {
    $file = ($this->store)(FakeScanner::EICAR);

    expect(readable($this->reader, $file))->toBeFalse()
        ->and(scanState($this->company->id))->toBe(['scan' => ['infected'], 'notices' => [$file => 'Soubor obsahoval virus (Eicar-Test-Signature), proto jsme ho smazali.']])
        ->and(storedContent($this->company->id))->toBeNull();

    // Znovu nahraný stejný obsah zůstane skrytý a druhé upozornění nevznikne.
    expect(($this->store)(FakeScanner::EICAR))->toBe($file)
        ->and(readable($this->reader, $file))->toBeFalse()
        ->and(scanState($this->company->id)['notices'])->toHaveCount(1)
        ->and(fn () => app(Files::class)->recordScan(Actor::system($this->company->id), $file, ScanStatus::Clean))->toThrow(FileRejected::class);
});

it('stejný zavirovaný obsah k jinému subjektu dostane vlastní upozornění', function () {
    $first = ($this->store)(FakeScanner::EICAR);
    $other = People::create($this->company, 'Jiný', '+420777654321');
    $second = ($this->store)(FakeScanner::EICAR, $other);

    expect($second)->not->toBe($first)
        ->and(array_keys(scanState($this->company->id)['notices']))->toEqualCanonicalizing([$first, $second]);
});

it('Word jde stejnou karanténou: čitelný je až po čisté kontrole virů', function () {
    Queue::fake([ScanFileObject::class]);
    $word = OfficeFixtures::docx();
    $file = app(Files::class)->storeIncoming(Actor::system($this->company->id), FileFixtures::stream($word), 'person', $this->person, 'communication');
    $scan = pushedScan();
    expect(readable($this->reader, $file))->toBeFalse();

    app()->call([$scan, 'handle']);

    expect(readable($this->reader, $file))->toBeTrue()
        ->and(storedContent($this->company->id))->toBe($word);
});

it('obsah, který skener neprohlédne celý, se jen skryje jako neověřitelný, bez technického názvu', function () {
    $file = ($this->store)(FakeScanner::LIMITS_EXCEEDED);

    expect(readable($this->reader, $file))->toBeFalse()
        ->and(scanState($this->company->id))->toBe(['scan' => ['unverifiable'], 'notices' => [
            $file => 'Soubor nešlo ověřit: kontrola virů ho nedokázala celý prohlédnout, proto zůstane skrytý.',
        ]])
        ->and(storedContent($this->company->id))->toBe(FileFixtures::png(FakeScanner::LIMITS_EXCEEDED));
});

it('soubor smazaný před zpracováním výsledku nezablokuje upozornění dalším souborům a firmám', function () {
    Queue::fake([ScanFileObject::class]);
    $deleted = ($this->store)(FakeScanner::EICAR);
    app(Files::class)->recordScan(Actor::system($this->company->id), $deleted, ScanStatus::Infected, 'Eicar-Test-Signature');
    app(Files::class)->delete(Actor::system($this->company->id), $deleted);
    [, $other] = Companies::two();
    $person = People::create($other, 'Jiný', '+420777999888');
    $otherFile = app(Files::class)->storeIncoming(Actor::system($other->id), FileFixtures::stream(FileFixtures::png('jiný')), 'person', $person, 'communication');
    app(Files::class)->recordScan(Actor::system($other->id), $otherFile, ScanStatus::Infected, 'Eicar-Test-Signature');

    expect(scanState($other->id)['notices'])->toHaveKey($otherFile)
        ->and(DB::connection('pgsql_owner')->table('event_consumers')->where('name', 'files.notify_scan_results')->value('failures'))->toBe(0);
});

it('nové nahrání pošle ke kontrole jeden job, opakované nahrání ohlášené vazby taky jeden', function () {
    Queue::fake([ScanFileObject::class]);
    ($this->store)();
    test()->artisan('events:work', ['--once' => true])->assertSuccessful();
    Queue::assertPushed(ScanFileObject::class, 1);

    ($this->store)();
    Queue::assertPushed(ScanFileObject::class, 2);
});

it('čistý příchozí soubor je po kontrole dostupný řemeslníkovi', function () {
    $file = ($this->store)();

    // Kontrolu pošle konzument `file.stored`, do té doby soubor dostupný není.
    expect(readable($this->reader, $file))->toBeFalse()
        ->and(scanState($this->company->id))->toBe(['scan' => ['clean'], 'notices' => []])
        ->and(readable($this->reader, $file))->toBeTrue();
});

it('při výpadku kontroly soubor dostupný není a kontrola se třikrát opakuje', function () {
    Queue::fake([ScanFileObject::class]);
    $file = ($this->store)();
    $job = pushedScan();
    app(FakeScanner::class)->unavailable = true;

    expect(fn () => app()->call([$job, 'handle']))->toThrow(ScannerUnavailable::class)
        ->and(readable($this->reader, $file))->toBeFalse()
        ->and($job->maxExceptions)->toBe(3);

    app(FakeScanner::class)->unavailable = false;
    app()->call([$job, 'handle']);
    expect(readable($this->reader, $file))->toBeTrue();
});

it('po vyčerpání pokusů zůstane soubor skrytý, řemeslník dostane upozornění a nové nahrání kontrolu zopakuje', function () {
    Queue::fake([ScanFileObject::class]);
    $file = ($this->store)();
    $job = pushedScan();

    $job->failed(new ScannerUnavailable('nedostupné'));
    $job->failed(new ScannerUnavailable('nedostupné'));

    expect(readable($this->reader, $file))->toBeFalse()
        ->and(scanState($this->company->id))->toBe(['scan' => ['pending'], 'notices' => [
            $file => 'Soubor se nepodařilo zkontrolovat na viry, proto zatím zůstává skrytý. Nahraj ho prosím znovu.',
        ]]);

    ($this->store)();
    app()->call([Queue::pushed(ScanFileObject::class)->last(), 'handle']);
    expect(readable($this->reader, $file))->toBeTrue();
});

it('obnova po pádu před dokončením souboru kontrolu spustí', function () {
    $store = new FailingObjectStore;
    $store->failAfterPut = true;
    app()->instance(ObjectStore::class, $store);
    expect(fn () => ($this->store)())->toThrow(RuntimeException::class, 'Porucha po zápisu');
    $store->failAfterPut = false;
    $object = CompanyContext::run($this->company->id, fn () => DB::table('file_objects')->value('id'));
    $file = CompanyContext::run($this->company->id, fn () => DB::table('files')->value('id'));

    expect(app(Files::class)->recover(Actor::system($this->company->id), (string) $object))->toBeTrue()
        ->and(scanState($this->company->id)['scan'])->toBe(['clean'])
        ->and(readable($this->reader, (string) $file))->toBeTrue();
});

it('upozornění se neztratí, když proces spadne hned po zápisu verdiktu', function () {
    Queue::fake([ScanFileObject::class]);
    $file = ($this->store)();

    // Verdikt je zapsaný, job, který by upozornil, už nedoběhl.
    app(Files::class)->recordScan(Actor::system($this->company->id), $file, ScanStatus::Infected, 'Eicar-Test-Signature');

    expect(scanState($this->company->id)['notices'])->toHaveKey($file);
});

it('systémová kopie zavirovaného obsahu dostane událost i upozornění, i když příchozí vazba zmizela', function () {
    Queue::fake([ScanFileObject::class]);
    $incoming = ($this->store)(FakeScanner::EICAR);
    $trusted = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png(FakeScanner::EICAR)), 'person', $this->person, 'communication');
    app(Files::class)->delete(Actor::system($this->company->id), $incoming);

    app()->call([pushedScan(), 'handle']);

    expect(scanState($this->company->id))->toBe(['scan' => ['infected'], 'notices' => [$trusted => 'Soubor obsahoval virus (Eicar-Test-Signature), proto jsme ho smazali.']])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('domain_events')->where('type', 'file.scanned')->pluck('aggregate_id')->all()))->toBe([$trusted]);
});

it('v nočním okně údržby ukládání (i systémové) vrátí odmítnutí s časem a kontrola počká', function () {
    config(['files.maintenance.enabled' => true, 'files.maintenance.start' => '01:00', 'files.maintenance.minutes' => 30, 'files.maintenance.timezone' => 'Europe/Prague']);
    $this->travelTo(now('Europe/Prague')->setTime(12, 0));
    Queue::fake([ScanFileObject::class]);
    $file = ($this->store)();
    $job = pushedScan();
    $this->travelTo(now('Europe/Prague')->setTime(1, 10)->addDay());

    foreach ([fn () => ($this->store)('jiný obsah'), fn () => app(Files::class)->storeTrusted(
        Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png('doklad')), 'person', $this->person, 'communication',
    )] as $upload) {
        try {
            $upload();
            $this->fail('Ukládání v okně údržby mělo být odmítnuto.');
        } catch (FileRejected $rejected) {
            expect($rejected->reasonCode)->toBe(FileRejected::MAINTENANCE)->and($rejected->data['retry_after'])->toBe(20 * 60)
                ->and($rejected->getMessage())->toBe('Probíhá noční údržba kontroly virů, soubor půjde nahrát za chvíli.');
        }
    }
    app()->call([$job, 'handle']);
    expect(scanState($this->company->id)['scan'])->toBe(['pending']);

    $this->travel(21)->minutes();
    app()->call([$job, 'handle']);
    expect(readable($this->reader, $file))->toBeTrue();
});

it('kontrola běží jen za firmu souboru', function () {
    Queue::fake([ScanFileObject::class]);
    [, $other] = Companies::two();
    $file = ($this->store)();
    $object = CompanyContext::run($this->company->id, fn () => DB::table('file_objects')->value('id'));

    app()->call([new ScanFileObject($other->id, (string) $object), 'handle']);

    expect(scanState($this->company->id)['scan'])->toBe(['pending'])
        ->and(fn () => app(Files::class)->recordScan(Actor::system($other->id), $file, ScanStatus::Clean))->toThrow(ModelNotFoundException::class);
});

it('v testech je okno údržby vypnuté, takže sada nezávisí na denní době', function () {
    $this->travelTo(now('Europe/Prague')->setTime(1, 10));

    expect(MaintenanceWindow::secondsLeft())->toBeNull()
        ->and(($this->store)())->toBeString();
});

it('fake kontrolu jde zvolit jen v testech a lokálním vývoji', function () {
    config(['files.scanner' => 'clamav']);
    expect(app(VirusScanner::class)->name())->toBe('clamav');
    config(['files.scanner' => 'fake']);
    expect(app(VirusScanner::class))->toBe(app(FakeScanner::class));

    app()->detectEnvironment(fn () => 'production');
    try {
        expect(fn () => app(VirusScanner::class))->toThrow(LogicException::class, 'FILES_SCANNER=fake');
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});

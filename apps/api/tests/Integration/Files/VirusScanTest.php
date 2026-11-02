<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Actions\RecordScanResult;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Scanning\Scanners\Fake\FakeScanner;
use App\Domain\Files\Scanning\ScannerUnavailable;
use App\Domain\Files\Scanning\VirusScanner;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CistaDatabaze;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Firmy;
use Tests\Support\People;

uses(CistaDatabaze::class);

beforeEach(function () {
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$this->company] = Firmy::dve();
    $this->person = People::create($this->company, 'Zákazník', '+420777123456');
});

/** Stav kontroly obsahu a upozornění k souborům firmy. */
function scanState(string $companyId): array
{
    return CompanyContext::run($companyId, fn () => [
        'scan' => DB::table('file_objects')->pluck('scan_status')->all(),
        'notices' => DB::table('proposals')->where('type', 'notice')->where('subject_type', 'file')->pluck('subject_id')->all(),
    ]);
}

function readable(string $companyId, string $fileId): bool
{
    try {
        CompanyContext::run($companyId, fn () => app(Files::class)->read($fileId));

        return true;
    } catch (RuntimeException) {
        return false;
    }
}

it('testovací soubor EICAR se nikdy nezobrazí a řemeslník dostane upozornění', function () {
    $files = app(Files::class);
    $file = $files->storeIncoming(Actor::system($this->company->id), 'priloha '.FakeScanner::EICAR, 'person', $this->person, 'communication');

    expect(readable($this->company->id, $file))->toBeFalse()
        ->and(scanState($this->company->id))->toBe(['scan' => ['infected'], 'notices' => [$file]]);

    // Znovu nahraný stejný obsah zůstane skrytý a druhé upozornění nevznikne.
    $again = $files->storeIncoming(Actor::system($this->company->id), 'priloha '.FakeScanner::EICAR, 'person', $this->person, 'communication');
    expect($again)->toBe($file)->and(readable($this->company->id, $file))->toBeFalse()
        ->and(scanState($this->company->id)['notices'])->toBe([$file]);

    // Zavirovaný obsah nejde označit za čistý ani přímým zápisem v akci.
    $object = CompanyContext::run($this->company->id, fn () => DB::table('file_objects')->value('id'));
    expect(fn () => app(Actions::class)->run(Actor::system($this->company->id), new class($object) implements Action
    {
        public function __construct(public string $objectId) {}

        public function handle(ActionContext $context): array
        {
            return ['updated' => DB::table('file_objects')->where('id', $this->objectId)->update(['scan_status' => 'clean'])];
        }
    }))->toThrow(QueryException::class, 'zůstává skrytý');
});

it('čistý soubor je po kontrole dostupný, příchozí i systémový', function (string $method) {
    $file = app(Files::class)->{$method}(Actor::system($this->company->id), 'fotka', 'person', $this->person, 'communication');

    expect(readable($this->company->id, $file))->toBeTrue()
        ->and(scanState($this->company->id))->toBe(['scan' => ['clean'], 'notices' => []]);
})->with(['příchozí' => 'storeIncoming', 'systémový' => 'storeTrusted']);

it('zavirovaný soubor neprojde ani jako důvěryhodný', function () {
    $file = app(Files::class)->storeTrusted(Actor::system($this->company->id), FakeScanner::EICAR, 'person', $this->person, 'communication');

    expect(readable($this->company->id, $file))->toBeFalse();
});

it('při výpadku kontroly soubor dostupný není a kontrola se opakuje', function () {
    Queue::fake();
    $file = app(Files::class)->storeIncoming(Actor::system($this->company->id), 'faktura', 'person', $this->person, 'communication');
    $job = Queue::pushed(ScanFileObject::class)->first();
    app(FakeScanner::class)->unavailable = true;

    expect(fn () => app()->call([$job, 'handle']))->toThrow(ScannerUnavailable::class)
        ->and(readable($this->company->id, $file))->toBeFalse()
        ->and($job->tries)->toBeGreaterThan(1)
        ->and($job->backoff)->not->toBe([]);

    app(FakeScanner::class)->unavailable = false;
    app()->call([$job, 'handle']);
    expect(readable($this->company->id, $file))->toBeTrue();
});

it('po vyčerpání pokusů zůstane soubor skrytý, řemeslník dostane upozornění a nové nahrání kontrolu zopakuje', function () {
    Queue::fake();
    $files = app(Files::class);
    $file = $files->storeIncoming(Actor::system($this->company->id), 'smlouva', 'person', $this->person, 'communication');
    $job = Queue::pushed(ScanFileObject::class)->first();

    $job->failed(new ScannerUnavailable('nedostupné'));
    $job->failed(new ScannerUnavailable('nedostupné'));

    expect(readable($this->company->id, $file))->toBeFalse()
        ->and(scanState($this->company->id))->toBe(['scan' => ['failed'], 'notices' => [$file]]);

    $files->storeIncoming(Actor::system($this->company->id), 'smlouva', 'person', $this->person, 'communication');
    Queue::assertPushed(ScanFileObject::class, 2);
    app()->call([Queue::pushed(ScanFileObject::class)->last(), 'handle']);
    expect(readable($this->company->id, $file))->toBeTrue();
});

it('kontrola běží za firmu souboru a jiná firma výsledek nezmění', function () {
    Queue::fake();
    [, $other] = Firmy::dve();
    app(Files::class)->storeIncoming(Actor::system($this->company->id), 'obsah', 'person', $this->person, 'communication');
    $object = CompanyContext::run($this->company->id, fn () => DB::table('file_objects')->value('id'));

    $result = app(Actions::class)->run(Actor::system($other->id), new RecordScanResult($object, 'clean'));

    expect($result->data['updated'])->toBeFalse()
        ->and(scanState($this->company->id)['scan'])->toBe(['pending']);
});

it('ve frontě se používá adaptér z konfigurace', function () {
    config(['files.scanner' => 'clamav']);
    expect(app(VirusScanner::class)->name())->toBe('clamav');
    config(['files.scanner' => 'fake']);
    expect(app(VirusScanner::class))->toBe(app(FakeScanner::class));
});

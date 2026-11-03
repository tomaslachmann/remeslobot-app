<?php

use App\Domain\Actions\Actor;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Scanning\Scanners\Fake\FakeScanner;
use App\Domain\Files\Scanning\ScannerUnavailable;
use App\Domain\Files\Scanning\VirusScanner;
use App\Domain\Files\ScanStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CistaDatabaze;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Firmy;
use Tests\Support\People;

uses(CistaDatabaze::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    [$this->company] = Firmy::dve();
    $user = Firmy::user();
    Firmy::clen($this->company, $user);
    $this->reader = Actor::tradesman($this->company->id, $user->id);
    $this->person = People::create($this->company, 'Zákazník', '+420777123456');
    $this->incoming = fn (string $suffix = '') => app(Files::class)->storeIncoming(
        Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png($suffix)), 'person', $this->person, 'communication',
    );
});

/** Stav kontroly obsahu a oznámení k souborům firmy. */
function scanState(string $companyId): array
{
    return CompanyContext::run($companyId, fn () => [
        'scan' => DB::table('file_objects')->pluck('scan_status')->all(),
        'notices' => DB::table('proposals')->where('type', 'notice')->where('subject_type', 'file')->pluck('subject_id')->all(),
    ]);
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

it('testovací soubor EICAR se nikdy nezobrazí a řemeslník dostane upozornění', function () {
    $file = ($this->incoming)(FakeScanner::EICAR);

    expect(readable($this->reader, $file))->toBeFalse()
        ->and(scanState($this->company->id))->toBe(['scan' => [ScanStatus::Infected->value], 'notices' => [$file]]);

    // Znovu nahraný stejný obsah zůstane skrytý a druhé oznámení nevznikne.
    expect(($this->incoming)(FakeScanner::EICAR))->toBe($file)
        ->and(readable($this->reader, $file))->toBeFalse()
        ->and(scanState($this->company->id)['notices'])->toBe([$file])
        // Zavirovaný verdikt nejde přepsat na čistý.
        ->and(fn () => app(Files::class)->recordScan(Actor::system($this->company->id), $file, ScanStatus::Clean))->toThrow(FileRejected::class);
});

it('čistý příchozí soubor je po kontrole dostupný řemeslníkovi', function () {
    $file = ($this->incoming)();

    expect(readable($this->reader, $file))->toBeTrue()
        ->and(scanState($this->company->id))->toBe(['scan' => [ScanStatus::Clean->value], 'notices' => []]);
});

it('při výpadku kontroly soubor dostupný není a kontrola se opakuje', function () {
    Queue::fake([ScanFileObject::class]);
    $file = ($this->incoming)();
    $job = Queue::pushed(ScanFileObject::class)->first();
    app(FakeScanner::class)->unavailable = true;

    expect(fn () => app()->call([$job, 'handle']))->toThrow(ScannerUnavailable::class)
        ->and(readable($this->reader, $file))->toBeFalse()
        ->and($job->tries)->toBeGreaterThan(1)
        ->and($job->backoff)->not->toBe([]);

    app(FakeScanner::class)->unavailable = false;
    app()->call([$job, 'handle']);
    expect(readable($this->reader, $file))->toBeTrue();
});

it('po vyčerpání pokusů zůstane soubor skrytý, řemeslník dostane upozornění a nové nahrání kontrolu zopakuje', function () {
    Queue::fake([ScanFileObject::class]);
    $file = ($this->incoming)();
    $job = Queue::pushed(ScanFileObject::class)->first();

    $job->failed(new ScannerUnavailable('nedostupné'));
    $job->failed(new ScannerUnavailable('nedostupné'));

    expect(readable($this->reader, $file))->toBeFalse()
        ->and(scanState($this->company->id))->toBe(['scan' => [ScanStatus::Pending->value], 'notices' => [$file]]);

    ($this->incoming)();
    Queue::assertPushed(ScanFileObject::class, 2);
    app()->call([Queue::pushed(ScanFileObject::class)->last(), 'handle']);
    expect(readable($this->reader, $file))->toBeTrue();
});

it('kontrola běží jen za firmu souboru', function () {
    Queue::fake([ScanFileObject::class]);
    [, $other] = Firmy::dve();
    $file = ($this->incoming)();
    $object = CompanyContext::run($this->company->id, fn () => DB::table('file_objects')->value('id'));

    // Job za cizí firmu obsah nenajde a nic nezapíše.
    app()->call([new ScanFileObject($other->id, $object), 'handle']);

    expect(scanState($this->company->id)['scan'])->toBe([ScanStatus::Pending->value])
        ->and(fn () => app(Files::class)->recordScan(Actor::system($other->id), $file, ScanStatus::Clean))->toThrow(ModelNotFoundException::class);
});

it('ve frontě se používá adaptér z konfigurace', function () {
    config(['files.scanner' => 'clamav']);
    expect(app(VirusScanner::class)->name())->toBe('clamav');
    config(['files.scanner' => 'fake']);
    expect(app(VirusScanner::class))->toBe(app(FakeScanner::class));
});

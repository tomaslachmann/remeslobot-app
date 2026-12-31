<?php

use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobSite;
use App\Domain\Jobs\JobStatus;
use Tests\Support\Assistant\AddressTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Obnova tahu, který spadl uprostřed `save_job_address` (#866, recenze #883): volání se opakuje se
 * stejným klíčem a stejným vstupem, jen svět kolem se mezitím mohl změnit. Geocoding může nabídnout
 * něco jiného nebo vypadnout a zákazníkovi mohla přibýt zakázka; adresa přesto skončí u zakázky,
 * kterou volání určilo napoprvé, a nic nevznikne dvakrát.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
});

afterEach(fn () => Turns::repairInserts());

/**
 * Tah s jedním voláním `save_job_address`, který spadne na zápisu do `$table`; `$between` změní svět
 * mezi pádem a obnovou. Vrátí výstup volání z obnovy.
 */
function recoveredAddressCall(Company $company, string $room, array $input, ?Closure $between = null, string $table = 'assistant_turn_steps', ?string $kind = 'tool_result'): ToolOutcome
{
    AddressTurns::script($input);
    Turns::breakInserts($table, $kind);
    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    RecordingDecision::forget();
    if ($between !== null) {
        $between();
    }
    Turns::run($company, $room);

    return RecordingDecision::output('call_address_0');
}

// Karta poptávky vzniká až na konci tahu (#1198), před předáním zálohy: pád tam nechá poptávku i adresu uložené a obnova jen doplní kartu.
it('pád při kartě poptávky na konci tahu: obnovený tah poptávku ani adresu nezdvojí a kartu doplní', function () {
    $a = Companies::create('Hájek instalatérství');
    [$room] = AddressTurns::room($a);
    AddressTurns::script(['address' => AddressTurns::TEXT, 'title' => 'Oprava kohoutku']);
    Turns::breakInserts('proposals');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    $crashed = [count(AddressTurns::jobs($a)), count(AddressTurns::notices($a)), AddressTurns::jobs($a)[0]['job_site_address'] ?? null, count(Turns::handoffs($a))];
    Turns::repairInserts();
    Turns::run($a, $room);
    $jobs = AddressTurns::jobs($a);

    expect($crashed)->toBe([1, 0, AddressTurns::TEXT, 0])
        ->and($jobs)->toHaveCount(1)
        ->and($jobs[0]['job_site_address'])->toBe(AddressTurns::TEXT)
        ->and(AddressTurns::notices($a))->toBe(['Nová poptávka: Oprava kohoutku'])
        ->and(Jobs::events($a, 'job.site_set'))->toHaveCount(1);
});

it('obnova volání, které založilo poptávku, se drží své poptávky, i když zákazníkovi mezitím přibyla další zakázka', function (string $table, ?string $kind) {
    $a = Companies::create('Hájek instalatérství');
    [$room, $customer] = AddressTurns::room($a);
    $second = null;

    $outcome = recoveredAddressCall($a, $room, ['address' => AddressTurns::TEXT, 'title' => 'Oprava kohoutku'], function () use ($a, $customer, &$second) {
        $second = Jobs::create($a, $customer, 'Nová dlažba');
    }, $table, $kind);
    $jobs = AddressTurns::jobs($a);

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith('Zákazník neměl otevřenou zakázku')->toContain($jobs[0]['id'], 'na mapě se nenašla')
        ->and($jobs)->toHaveCount(2)
        ->and($jobs[0])->toMatchArray(['title' => 'Oprava kohoutku', 'job_site_address' => AddressTurns::TEXT])
        ->and($jobs[1])->toMatchArray(['id' => $second, 'job_site_address' => null])
        // Řemeslník o poptávce ví právě jednou kartou; ruční zakázka řemeslníka kartu nemá (#1198).
        ->and(AddressTurns::notices($a))->toBe(['Nová poptávka: Oprava kohoutku'])
        ->and(Jobs::events($a, 'job.site_set'))->toHaveCount(1);
})->with([
    'pád po uložení adresy' => ['assistant_turn_steps', 'tool_result'],
]);

it('obnova volání u otevřené zakázky se drží zakázky, ke které už uložilo, i když zákazníkovi mezitím přibyla další', function () {
    $a = Companies::create('Hájek instalatérství');
    [$room, $customer] = AddressTurns::room($a);
    $jobId = Jobs::create($a, $customer, 'Oprava kohoutku');
    $second = null;

    $outcome = recoveredAddressCall($a, $room, ['address' => AddressTurns::TEXT], function () use ($a, $customer, &$second) {
        $second = Jobs::create($a, $customer, 'Nová dlažba');
    });

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith(SaveJobAddressTool::notFound($jobId))
        ->and(Jobs::load($a, $jobId)->site())->toEqual(new JobSite(AddressTurns::TEXT))
        ->and(Jobs::load($a, (string) $second)->site())->toBeNull()
        ->and(Jobs::events($a, 'job.site_set'))->toHaveCount(1);
});

it('obnova potvrzení místa se drží zakázky, u které už potvrdilo: neověří podruhé, i když zákazníkovi mezitím přibyla další zakázka', function () {
    $a = Companies::create('Hájek instalatérství');
    [$room, $customer] = AddressTurns::room($a);
    $jobId = Jobs::create($a, $customer, 'Oprava kohoutku');
    AddressTurns::offerKolin();
    AddressTurns::turn($a, $room, ['address' => AddressTurns::TEXT]);
    Rooms::sms($a, AddressTurns::PHONE, 'Ano, v Kolíně.');
    $crashed = null;
    $second = null;

    $outcome = recoveredAddressCall($a, $room, ['place_id' => 'place-kolin'], function () use ($a, $customer, $jobId, &$crashed, &$second) {
        $crashed = Jobs::load($a, $jobId);
        $second = Jobs::create($a, $customer, 'Nová dlažba');
    });
    $job = Jobs::load($a, $jobId);

    // Před pádem už bylo ověřeno; obnova jen vrátí stejný výsledek.
    expect($crashed?->site())->toEqual(new JobSite(AddressTurns::TEXT, 'place-kolin'))
        ->and($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith(SaveJobAddressTool::verified($jobId))
        ->and($job->site())->toEqual(new JobSite(AddressTurns::TEXT, 'place-kolin'))
        ->and($job->version)->toBe($crashed?->version)
        ->and(Jobs::load($a, (string) $second)->site())->toBeNull()
        ->and(array_column(Jobs::events($a, 'job.site_set'), 'payload'))->toBe([['verified' => false], ['verified' => true]])
        ->and(app(FakeGeocoding::class)->queries())->toBe([AddressTurns::TEXT]);
});

it('obnova volání bez změny kolem nezapíše druhou událost ani nezvedne verzi', function (bool $offered) {
    $a = Companies::create('Hájek instalatérství');
    [$room, $customer] = AddressTurns::room($a);
    $jobId = Jobs::create($a, $customer, 'Oprava kohoutku');
    $candidates = $offered ? AddressTurns::offerKolin() : [];
    $version = null;

    $outcome = recoveredAddressCall($a, $room, ['address' => AddressTurns::TEXT], function () use ($a, $jobId, &$version) {
        $version = Jobs::load($a, $jobId)->version;
    });
    $job = Jobs::load($a, $jobId);

    expect($outcome->text)->toStartWith($offered ? SaveJobAddressTool::offered($jobId, $candidates) : SaveJobAddressTool::notFound($jobId))
        ->and($job->site())->toEqual(new JobSite(AddressTurns::TEXT))
        ->and($job->version)->toBe($version)
        ->and(Jobs::events($a, 'job.site_set'))->toHaveCount(1)
        ->and(AddressTurns::jobs($a))->toHaveCount(1);
})->with(['s nabídkou z mapy' => [true], 'bez nabídky' => [false]]);

it('obnova volání, kterému mapa po pádu nabídne něco jiného, nespadne a nabídku nahradí', function () {
    $a = Companies::create('Hájek instalatérství');
    [$room, $customer] = AddressTurns::room($a);
    $jobId = Jobs::create($a, $customer, 'Oprava kohoutku');
    [$kolin] = AddressTurns::offerKolin();
    // První návrh zůstává, liší se až druhý: otisk nabídky musí nést všechny.
    $fresh = new AddressCandidate('place-kolin-2', 'Dlouhá 12a, 280 02 Kolín, Česko');

    // Klíč uložení s nabídkou nese její otisk: pod jedním klíčem by jiná nabídka byla jiný vstup a obnova by padala pořád.
    $outcome = recoveredAddressCall($a, $room, ['address' => AddressTurns::TEXT], fn () => app(FakeGeocoding::class)->offer(AddressTurns::TEXT, $kolin, $fresh));
    $job = Jobs::load($a, $jobId);

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith(SaveJobAddressTool::offered($jobId, [$kolin, $fresh]))
        ->and($job->site())->toEqual(new JobSite(AddressTurns::TEXT))
        ->and($job->offeredPlaceIds())->toBe(['place-kolin', 'place-kolin-2'])
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('obnova volání s nabídkou, jehož zakázka se mezitím uzavřela, nespadne a adresu se stejnou nabídkou uloží k nové zakázce', function () {
    $a = Companies::create('Hájek instalatérství');
    [$room, $customer] = AddressTurns::room($a);
    $closed = Jobs::create($a, $customer, 'Oprava kohoutku');
    $candidates = AddressTurns::offerKolin();
    $next = null;

    // Klíč uložení s nabídkou nese i zakázku: pod jedním klíčem by jiná zakázka byla jiný vstup a obnova by padala pořád.
    $outcome = recoveredAddressCall($a, $room, ['address' => AddressTurns::TEXT], function () use ($a, $customer, $closed, &$next) {
        CompanyActions::run($a, new OverrideJobStatus($closed, JobStatus::Lost, Jobs::load($a, $closed)->version, CloseReason::CustomerRejected));
        $next = Jobs::create($a, $customer, 'Nová dlažba');
    });
    $job = Jobs::load($a, (string) $next);

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith(SaveJobAddressTool::offered((string) $next, $candidates))
        ->and($job->site())->toEqual(new JobSite(AddressTurns::TEXT))
        ->and($job->offeredPlaceIds())->toBe(['place-kolin', 'place-kutna-hora'])
        ->and(Turns::all($a)[0]->state)->toBe('done');
});

it('obnova volání, kterému mapa po pádu vypadne, nespadne a dřívější nabídku nesmaže', function () {
    $a = Companies::create('Hájek instalatérství');
    [$room, $customer] = AddressTurns::room($a);
    $jobId = Jobs::create($a, $customer, 'Oprava kohoutku');
    AddressTurns::offerKolin();

    // Uložení bez nabídky jde pod klíčem volání; kdyby pod ním už leželo uložení s nabídkou, byl by to jiný vstup.
    $outcome = recoveredAddressCall($a, $room, ['address' => AddressTurns::TEXT], fn () => app(FakeGeocoding::class)->unavailable());
    $job = Jobs::load($a, $jobId);

    expect($outcome->isError)->toBeFalse()
        ->and($outcome->text)->toStartWith(SaveJobAddressTool::unavailable($jobId))
        ->and($job->site())->toEqual(new JobSite(AddressTurns::TEXT))
        ->and($job->offeredPlaceIds())->toBe(['place-kolin', 'place-kutna-hora'])
        ->and(Jobs::events($a, 'job.site_set'))->toHaveCount(1);
});

it('obnova volání, které uložilo při výpadku mapy, po jejím návratu nespadne a nabídku doplní', function () {
    $a = Companies::create('Hájek instalatérství');
    [$room, $customer] = AddressTurns::room($a);
    $jobId = Jobs::create($a, $customer, 'Oprava kohoutku');
    $candidates = AddressTurns::offerKolin();
    app(FakeGeocoding::class)->unavailable();

    $outcome = recoveredAddressCall($a, $room, ['address' => AddressTurns::TEXT], fn () => app(FakeGeocoding::class)->unavailable(false));

    expect($outcome->text)->toStartWith(SaveJobAddressTool::offered($jobId, $candidates))
        ->and(Jobs::load($a, $jobId)->offeredPlaceIds())->toBe(['place-kolin', 'place-kutna-hora']);
});

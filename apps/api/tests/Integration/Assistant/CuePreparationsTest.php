<?php

use App\Domain\Assistant\Modes\Watcher\WatcherServiceProvider;
use App\Domain\Events\EventConsumers;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\CueProbe;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Příprava složky před probuzením myslícího tahu (#228): spouštěč podnětů ji volá pro každou událost, v transakci
 * konzumenta a dřív, než pro událost založí podnět. Na tom stojí, že tah vždy najde, co z události plyne.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Queue::fake();
    Proposals::registerTestModules();
    CueProbe::$calls = [];
    app()->tag([CueProbe::class], WatcherServiceProvider::CUE_PREPARATIONS);
    app()->forgetInstance(EventConsumers::class);
    app(EventConsumers::class)->run();
});

it('příprava běží v transakci konzumenta, před založením podnětu a i pro událost bez podnětu', function () {
    $company = Companies::create('Truhlářství Novák');
    $user = Proposals::tradesman($company);
    $room = Proposals::room($company);
    $card = Proposals::approval($company, $room);
    Proposals::answer($company, $user, $card, ['decision' => 'decline']);
    Turns::drainEvents();

    $settled = array_values(array_filter(CueProbe::$calls, fn (array $call) => $call['type'] === 'proposal.settled'));
    $others = array_filter(CueProbe::$calls, fn (array $call) => $call['type'] !== 'proposal.settled');

    expect($settled)->not->toBe([])
        ->and($others)->not->toBe([]);
    foreach (CueProbe::$calls as $call) {
        expect($call['transaction'])->toBeGreaterThan(0)->and($call['cue_existed'])->toBeFalse();
    }
});

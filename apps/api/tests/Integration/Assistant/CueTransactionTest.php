<?php

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueTrigger;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Rooms;

/*
 * Tabulka testů #222, první řádek: job `watcher` jde do fronty ve stejné transakci jako podnět.
 * Skutečná fronta `database` (`queue_jobs`), bez fake: pád konzumenta musí odnést obojí.
 */

uses(CleanDatabase::class);

it('pád konzumenta odnese podnět i job watcher, opakování je založí znovu', function () {
    config(['queue.default' => 'database']);
    $a = Companies::create('Hájek podlahy');
    $first = Rooms::sms($a, '+420777123456', 'Kape mi baterie.');
    Outbound::silent($a, (string) $first->senderPersonId);
    app(EventConsumers::class)->run();
    Rooms::sms($a, '+420777123456', 'A ještě ten kohoutek.');
    $event = CompanyContext::run($a->id, fn () => app(EventLog::class)->find((int) DB::table('domain_events')->where('type', 'room.message_received')->max('seq')));
    $thinkingJobs = fn () => DB::table('queue_jobs')->where('payload', 'like', '%AssistantMode:Watcher%')->count();
    $cues = fn () => CompanyContext::run($a->id, fn () => AssistantCue::query()->count());
    $inside = [];

    try {
        CompanyContext::run($a->id, function () use ($event, $thinkingJobs, &$inside) {
            DB::transaction(function () use ($event, $thinkingJobs, &$inside) {
                app(CueTrigger::class)->handle($event);
                $inside = [AssistantCue::query()->count(), $thinkingJobs()];

                throw new RuntimeException('Pád konzumenta před posunem kurzoru.');
            });
        });
    } catch (RuntimeException) {
    }

    expect($inside)->toBe([1, 1])
        ->and($cues())->toBe(0)
        ->and($thinkingJobs())->toBe(0);

    app(EventConsumers::class)->run();

    expect($cues())->toBe(1)->and($thinkingJobs())->toBe(1);
});

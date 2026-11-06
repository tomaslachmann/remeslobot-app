<?php

use App\Support\Tenancy\Connections;
use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;

uses(CleanDatabase::class);

/** Nejdelší povolená platnost zámku `withoutOverlapping` v minutách: po pádu scheduleru (SIGKILL) zámek visí do ní. */
const SCHEDULE_OVERLAP_LOCK_MAX_MINUTES = 10;

/**
 * Repliky scheduleru jako samostatné procesy, které v dané minutě souběžně pustí `schedule:run`.
 * Skutečné příkazy aplikace neběží: každá replika má prázdný `Schedule` jen se sondou, která
 * každou minutu zapíše, že běžela. Cache aplikace je `array` jako v testech: zámek musí držet
 * databázová cache sdílená replikami.
 *
 * @param  'configured'|'default-store'|'every-server'  $mode  zámek podle konfigurace aplikace
 *                                                             (`cache.schedule_store`, onOneServer), ve výchozí cache, nebo bez onOneServer
 * @return list<string> výstupy replik
 */
function runSchedulerReplicas(string $minute, string $mode = 'configured'): array
{
    $script = <<<'PHP'
        use Illuminate\Console\Scheduling\Schedule;

        Illuminate\Support\Facades\Date::setTestNow($argv[1]);
        $app->instance(Schedule::class, $schedule = new Schedule);
        if ($argv[2] !== 'default-store') {
            // Totéž, co dělá Console\Kernel se skutečným Schedule aplikace.
            $schedule->useCache(config('cache.schedule_store'));
        }
        if ($argv[2] === 'every-server') {
            Schedule::alwaysOnOneServer(false);
        }
        $schedule->call(fn () => Illuminate\Support\Facades\Cache::store('database')->forever('replica-probe:'.$argv[1].':'.getmypid(), true))
            ->name('replica-probe')
            ->everyMinute();
        Illuminate\Support\Facades\Artisan::call('schedule:run');
        echo Illuminate\Support\Facades\Artisan::output();
        PHP;

    $processes = array_map(
        fn () => AppProcess::start($script, [$minute, $mode], ['CACHE_STORE' => 'array']),
        range(1, 2),
    );

    return array_map(function ($process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));

        return $process->getOutput();
    }, $processes);
}

function probeRuns(string $minute): int
{
    return DB::connection(Connections::OWNER)->table('cache')->where('key', 'like', "%replica-probe:{$minute}:%")->count();
}

it('naplánovaný příkaz běží právě jednou za minutu i se dvěma replikami scheduleru', function () {
    foreach (['2026-11-02 12:00:00', '2026-11-02 12:01:00'] as $minute) {
        $outputs = runSchedulerReplicas($minute);

        expect(probeRuns($minute))->toBe(1, "V minutě {$minute} musí sonda běžet právě jednou.")
            ->and(collect($outputs)->filter(fn (string $output) => str_contains($output, 'Skipping [replica-probe]'))->count())
            ->toBe(1, 'Druhá replika musí sondu přeskočit: '.implode("\n", $outputs));
    }
});

it('test umí selhat: bez onOneServer, nebo se zámkem mimo databázovou cache běží příkaz dvakrát', function (string $mode) {
    runSchedulerReplicas('2026-11-02 12:00:00', $mode);

    expect(probeRuns('2026-11-02 12:00:00'))->toBe(2);
})->with(['every-server', 'default-store']);

it('každý naplánovaný příkaz aplikace běží na jednom serveru se zámky v databázové cache', function () {
    $events = app(Schedule::class)->events();

    expect($events)->not->toBeEmpty()
        ->and(config('cache.schedule_store'))->toBe('database');
    foreach ($events as $event) {
        expect($event->onOneServer)->toBeTrue(eventName($event).': naplánovaná closure potřebuje name(), jinak ji onOneServer vynechá.')
            ->and($event->mutex)->toBeInstanceOf(CacheEventMutex::class);
        /** @var CacheEventMutex $mutex */
        $mutex = $event->mutex;
        expect($mutex->store)->toBe('database', eventName($event).': zámky scheduleru musí být ve sdílené databázové cache.');
    }
});

it('withoutOverlapping má krátkou platnost zámku, aby po pádu scheduleru nevisel den', function () {
    $longLocks = collect(app(Schedule::class)->events())
        ->filter(fn (Event $event) => $event->withoutOverlapping && $event->expiresAt > SCHEDULE_OVERLAP_LOCK_MAX_MINUTES)
        ->map(eventName(...))
        ->values()
        ->all();

    expect($longLocks)->toBe([], 'withoutOverlapping(expiresAt: nejvýš '.SCHEDULE_OVERLAP_LOCK_MAX_MINUTES.' minut), výchozí je 24 h.');
});

function eventName(Event $event): string
{
    return $event instanceof CallbackEvent ? $event->getSummaryForDisplay() : (string) $event->command;
}

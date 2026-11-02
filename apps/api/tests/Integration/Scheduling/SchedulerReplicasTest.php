<?php

use App\Support\Tenancy\Connections;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CistaDatabaze;

uses(CistaDatabaze::class);

/**
 * Repliky scheduleru jako samostatné procesy, které v dané minutě souběžně pustí `schedule:run`.
 * Každá má naplánovanou sondu, která každou minutu zapíše, že běžela. Cache aplikace je `array`
 * jako v testech: zámek musí držet databázová cache sdílená replikami.
 *
 * @return list<string> výstupy replik
 */
function runSchedulerReplicas(string $minute, int $replicas = 2, bool $oneServer = true): array
{
    $script = <<<'PHP'
        Illuminate\Support\Facades\Date::setTestNow($argv[1]);
        $schedule = $app->make(Illuminate\Console\Scheduling\Schedule::class);
        if ($argv[2] === 'every-server') {
            Illuminate\Console\Scheduling\Schedule::alwaysOnOneServer(false);
        }
        $schedule->call(fn () => Illuminate\Support\Facades\Cache::store('database')->forever('replica-probe:'.$argv[1].':'.getmypid(), true))
            ->name('replica-probe')
            ->everyMinute();
        Illuminate\Support\Facades\Artisan::call('schedule:run');
        echo Illuminate\Support\Facades\Artisan::output();
        PHP;

    $processes = array_map(
        fn () => AppProcess::start($script, [$minute, $oneServer ? 'one-server' : 'every-server'], ['CACHE_STORE' => 'array']),
        range(1, $replicas),
    );

    return array_map(function ($process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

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
            ->and(collect($outputs)->filter(fn (string $output) => str_contains($output, 'already ran on another server'))->count())
            ->toBe(1, 'Druhá replika musí sondu přeskočit: '.implode("\n", $outputs));
    }
});

it('bez onOneServer by obě repliky pustily příkaz dvakrát (test umí selhat)', function () {
    runSchedulerReplicas('2026-11-02 12:00:00', oneServer: false);

    expect(probeRuns('2026-11-02 12:00:00'))->toBe(2);
});

it('každý naplánovaný příkaz aplikace běží na jednom serveru', function () {
    $events = app(Schedule::class)->events();

    expect($events)->not->toBeEmpty();
    foreach ($events as $event) {
        $name = $event instanceof CallbackEvent ? $event->getSummaryForDisplay() : (string) $event->command;

        expect($event->onOneServer)->toBeTrue("{$name}: naplánovaná closure potřebuje name(), jinak ji onOneServer vynechá.");
    }
});

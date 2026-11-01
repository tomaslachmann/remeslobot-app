<?php

use Illuminate\Console\Scheduling\Schedule;

// Mazání pod retenční rolí a retenci záznamů po commitu ověřuje tests/Integration/ZaznamVolaniModeluTest.

it('maže záznamy každý den plánovačem', function () {
    $prune = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'model:prune') && str_contains((string) $event->command, 'ModelCall'));

    expect($prune)->not->toBeNull()
        ->and($prune->expression)->toBe('10 3 * * *');
});

it('retence záznamů volání je nejvýš 30 dní, ani z prostředí ne delší', function (string $zProstredi, int $dni) {
    $_SERVER['AI_CALLS_RETENTION_DAYS'] = $zProstredi;

    try {
        expect((require config_path('ai.php'))['calls']['retention_days'])->toBe($dni);
    } finally {
        unset($_SERVER['AI_CALLS_RETENTION_DAYS']);
    }
})->with([
    'kratší zůstane' => ['7', 7],
    'delší se zkrátí' => ['365', 30],
]);

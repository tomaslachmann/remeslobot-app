<?php

use Illuminate\Console\Scheduling\Schedule;

// Mazání pod retenční rolí a strop retence na zapsaném záznamu ověřuje tests/Integration/Ai/ZaznamVolaniModeluTest.

it('maže záznamy každý den plánovačem', function () {
    $prune = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'model:prune') && str_contains((string) $event->command, 'ModelCall'));

    expect($prune)->not->toBeNull()
        ->and($prune->expression)->toBe('10 3 * * *');
});

<?php

use Illuminate\Console\Scheduling\Schedule;

// Mazání pod retenční rolí a strop retence na zapsaném záznamu ověřuje tests/Integration/Ai/ZaznamVolaniModeluTest.

// Hodinově: záznam tak zmizí nejvýš hodinu po konci retence (nejvýš 30 dní + 1 h, ADR 0040).
it('maže záznamy plánovačem každou hodinu', function () {
    $prune = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'model:prune') && str_contains((string) $event->command, 'ModelCall'));

    expect($prune)->not->toBeNull()
        ->and($prune->expression)->toBe('10 * * * *');
});

<?php

use App\Domain\Conversation\Blocks\ScheduleSlots;

/*
 * Den v týdnu u položek rozvrhu pro model (#1185): položka bez platného času zůstane beze změny.
 */

it('položka bez platného času zůstane beze změny, platná dostane den v týdnu', function () {
    $items = [
        ['start' => 'nesmysl', 'job' => 'A'],
        ['job' => 'B'],
        ['start' => '2026-11-10T08:00:00+01:00', 'job' => 'C'],
    ];

    expect(ScheduleSlots::withWeekday($items))->toBe([
        ['start' => 'nesmysl', 'job' => 'A'],
        ['job' => 'B'],
        ['start' => '2026-11-10T08:00:00+01:00', 'job' => 'C', 'weekday' => 'úterý'],
    ]);
});

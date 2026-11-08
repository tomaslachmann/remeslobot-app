<?php

use Carbon\CarbonImmutable;
use Tests\Support\Appointments;
use Tests\Support\Appointments\TickingTimer;
use Tests\Support\CompanyActions;

it('připomínka před koncem lhůty zapíše stejný okamžik, ve kterém rozhodla', function () {
    $scene = Appointments::scene();
    $slot = CarbonImmutable::now('Europe/Prague')->addWeeks(3)->setTime(10, 0);
    $id = $scene->held($scene->tradesman(), Appointments::slot($slot->format('Y-m-d H:i')));
    $deadline = $scene->load($id)->hold_expires_at;
    expect($deadline)->not->toBeNull();
    Appointments::ok(CompanyActions::run($scene->company, new TickingTimer($id, 'hold_expiring', $deadline)));
    expect($scene->load($id)->reminded_at?->equalTo($deadline->subSecond()))->toBeTrue()
        ->and(array_column($scene->events(), 'type'))->toContain('appointment.hold_expiring');
});

it('eskalace před začátkem zapíše stejný okamžik, ve kterém rozhodla', function () {
    $scene = Appointments::scene();
    $slot = CarbonImmutable::now('Europe/Prague')->addWeeks(3)->setTime(10, 0);
    $id = $scene->held($scene->tradesman(), Appointments::slot($slot->format('Y-m-d H:i')));
    $start = $slot;
    Appointments::ok(CompanyActions::run($scene->company, new TickingTimer($id, 'escalate_unconfirmed', $start)));
    expect($scene->load($id)->escalated_at?->equalTo($start->subSecond()))->toBeTrue()
        ->and(array_column($scene->events(), 'type'))->toContain('appointment.unconfirmed');
});

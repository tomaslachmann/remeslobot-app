<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Appointments\Actions\ReleaseLostHold;
use App\Domain\Appointments\Actions\ReleaseOrphanedReschedule;
use App\Domain\Calendar\AppointmentState;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;
use Tests\Support\Firmy;

/*
 * Izolace firem u termínů: RLS, složené cizí klíče (termín → zakázka a člen firmy, část →
 * termín téhož pracovníka) a akce, které cizí ID nevidí (404). Zákazník přes odkaz vidí jen
 * termíny vlastní zakázky.
 */

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

it('firma B nevidí termíny ani jejich části firmy A', function () {
    $a = Appointments::scene();
    $b = Appointments::scene(Firmy::vytvor('Novák instalace'));
    $id = $a->held($a->tradesman(), Appointments::slot('2026-11-11 09:00'));

    expect(CompanyActions::count($a->company, 'appointments'))->toBe(1)
        ->and(CompanyActions::count($b->company, 'appointments'))->toBe(0)
        ->and(CompanyActions::count($b->company, 'appointment_days'))->toBe(0)
        ->and(fn () => $b->load($id))->toThrow(ModelNotFoundException::class);
});

it('firma B nezmění termín firmy A: každý příkaz s jeho ID je 404', function (string $command) {
    $a = Appointments::scene();
    $b = Appointments::scene(Firmy::vytvor('Novák instalace'));
    $id = $a->held($a->tradesman(), Appointments::slot('2026-11-11 09:00'));

    $run = match ($command) {
        'confirm' => fn () => $b->confirm($b->customer(), $id),
        'propose' => fn () => $b->propose($b->tradesman(), $id, Appointments::slot('2026-11-12 09:00')),
        'decline' => fn () => $b->decline($b->customer(), $id),
        'cancel' => fn () => $b->cancel($b->tradesman(), $id),
        'release' => fn () => $b->release($b->tradesman(), $id),
    };

    expect($run)->toThrow(ModelNotFoundException::class)
        ->and($a->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($a->load($id)->version)->toBe(1);
})->with(['confirm', 'propose', 'decline', 'cancel', 'release']);

it('firma B neprodlouží lhůtu termínu firmy A a systém firmy B ho neuvolní', function (string $command) {
    $a = Appointments::scene();
    $b = Appointments::scene(Firmy::vytvor('Novák instalace'));
    $id = $a->held($a->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $this->travelTo(Appointments::at('2026-11-10 12:00'));
    Appointments::timers();
    Appointments::timers();
    $version = $a->load($id)->version;

    $run = match ($command) {
        'extend' => fn () => $b->extend($b->tradesman(), $id),
        'release_lost_hold' => fn () => CompanyActions::run($b->company, new ReleaseLostHold($id, $id)),
        'release_orphaned_reschedule' => fn () => CompanyActions::run($b->company, new ReleaseOrphanedReschedule($id)),
    };

    expect($run)->toThrow(ModelNotFoundException::class)
        ->and($a->load($id)->escalated_at)->not->toBeNull()
        ->and($a->load($id)->hold_extended_at)->toBeNull()
        ->and($a->load($id)->version)->toBe($version);
})->with(['extend', 'release_lost_hold', 'release_orphaned_reschedule']);

it('firma A nezaloží termín k zakázce ani pro pracovníka firmy B', function () {
    $a = Appointments::scene();
    $b = Appointments::scene(Firmy::vytvor('Novák instalace'));
    $foreignJob = new Appointments($a->company, $a->workerId, $a->customerId, $b->jobId);
    $foreignWorker = new Appointments($a->company, $b->workerId, $a->customerId, $a->jobId);

    expect(fn () => $foreignJob->hold($a->tradesman(), Appointments::slot('2026-11-11 09:00')))->toThrow(ModelNotFoundException::class)
        ->and(fn () => $foreignWorker->hold($a->tradesman(), Appointments::slot('2026-11-11 09:00')))->toThrow(ModelNotFoundException::class)
        ->and(CompanyActions::count($a->company, 'appointments'))->toBe(0);
});

it('zákazník přes odkaz nesáhne na termín cizí zakázky téže firmy', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $id = $other->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    expect(fn () => $scene->confirm($scene->customer(), $id))->toThrow(ModelNotFoundException::class)
        ->and($scene->load($id)->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($other->confirm($other->customer(), $id)->outcome)->toBe(Outcome::Ok);
});

it('databáze odmítne termín se zakázkou nebo pracovníkem jiné firmy a část cizího termínu', function () {
    $a = Appointments::scene();
    $b = Appointments::scene(Firmy::vytvor('Novák instalace'));
    $row = fn (array $override) => [
        'id' => (string) Str::uuid7(), 'company_id' => $a->company->id, 'job_id' => $a->jobId, 'worker_user_id' => $a->workerId,
        'kind' => 'survey', 'state' => 'agreed', 'proposed_by' => 'tradesman', 'version' => 1, ...$override,
    ];
    $insert = fn (string $table, array $values) => CompanyActions::run($a->company, new VlozRadek($table, $values), actor: Actor::system($a->company->id));

    expect(fn () => $insert('appointments', $row(['job_id' => $b->jobId])))->toThrow(QueryException::class, 'foreign key')
        ->and(fn () => $insert('appointments', $row(['worker_user_id' => $b->workerId])))->toThrow(QueryException::class, 'foreign key');

    $foreign = $b->held($b->tradesman(), Appointments::slot('2026-11-11 09:00'));
    expect(fn () => $insert('appointment_days', [
        'id' => (string) Str::uuid7(), 'company_id' => $a->company->id, 'appointment_id' => $foreign, 'worker_user_id' => $b->workerId,
        'local_date' => '2026-11-11', 'state' => 'agreed', 'during' => '[2026-11-11 08:00Z, 2026-11-11 09:00Z)',
    ]))->toThrow(QueryException::class, 'foreign key')
        ->and(CompanyContext::run($a->company->id, fn () => DB::table('appointment_days')->count()))->toBe(0);
});

it('databáze odmítne část termínu s nekonečnou mezí', function (string $during) {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $record = [
        'id' => (string) Str::uuid7(), 'company_id' => $scene->company->id,
        'appointment_id' => $id, 'worker_user_id' => $scene->workerId,
        'local_date' => '2026-11-11', 'state' => 'awaiting_customer', 'during' => $during,
    ];
    expect(fn () => CompanyActions::run($scene->company, new VlozRadek('appointment_days', $record), actor: Actor::system($scene->company->id)))
        ->toThrow(QueryException::class, 'appointment_days_during_check');
})->with([
    'do nekonečna' => ['[2026-11-11 08:00:00+00,infinity)'],
    'od minus nekonečna' => ['[-infinity,2026-11-11 08:00:00+00)'],
]);

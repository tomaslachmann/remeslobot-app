<?php

use App\Domain\Calendar\AppointmentState;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;

/*
 * Souběh nad časem pracovníka drží databáze: domluvené části se nepřekrývají (EXCLUDE).
 * Procesy čekají na zámek pracovníka, který test drží, a pak jdou za sebou.
 */
uses(CleanDatabase::class);

const APPOINTMENT_CONCURRENCY_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'appointment_race_test'");
    $actor = App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]);
    $appointments = app(App\Domain\Appointments\Appointments::class);
    $result = $appointments->confirm($actor, $argv[3], 'race:'.$argv[3]);
    echo $result->outcome->value.':'.($result->data['code'] ?? '');
    PHP;

/**
 * Řemeslník souběžně potvrdí termíny, až všechny procesy čekají na zámek pracovníka; vrátí
 * seřazené výsledky.
 *
 * @param  list<string>  $commands  ID termínů
 * @return list<string>
 */
function raceAppointments(Appointments $scene, array $commands): array
{
    $owner = DB::connection(Connections::OWNER);
    $lock = "appointment_days:{$scene->company->id}:{$scene->workerId}";
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$lock]);
    $processes = [];
    try {
        foreach ($commands as $command) {
            $processes[] = AppProcess::start(APPOINTMENT_CONCURRENCY_SCRIPT, [$scene->company->id, $scene->workerId, $command]);
        }
        AppProcess::waitUntilBlocked('appointment_race_test', count($commands), $processes);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
    }
    $outcomes = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $outcomes[] = trim($process->getOutput());
    }
    sort($outcomes);

    return $outcomes;
}

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

it('dvě souběžná potvrzení podržení stejného času: domluvený je jen jeden', function () {
    $novak = Appointments::scene();
    $first = $novak->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));
    $second = $novak->otherCustomer()->held($novak->assistant(), Appointments::slot('2026-11-11 09:00'));

    expect(raceAppointments($novak, [$first, $second]))->toBe(['ok:', 'rejected:time_taken'])
        ->and(array_map(fn (string $id) => $novak->load($id)->state, [$first, $second]))->toContain(AppointmentState::Agreed, AppointmentState::AwaitingTradesman);
});

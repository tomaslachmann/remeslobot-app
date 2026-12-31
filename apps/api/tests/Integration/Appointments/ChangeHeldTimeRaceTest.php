<?php

use App\Domain\Calendar\AppointmentState;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;

/*
 * Skutečný souběh dvou spojení (#137, ADR 0006): zákazník mění čekající čas z 9:00 na 10:00 a řemeslník ve stejnou chvíli
 * schvaluje 9:00 z karty. Příkaz karty nese verzi termínu, kterou řemeslník viděl. Vyhraje první, druhý skončí konfliktem;
 * 10:00 schválením 9:00 domluvené nebude. První proces drží řádek termínu a čeká na zámek pracovníka, který drží test,
 * druhý čeká na řádek.
 */
uses(CleanDatabase::class);

const CHANGE_RACE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'change_race_test'");
    Illuminate\Support\Facades\Date::setTestNow('2026-11-09T10:00:00+01:00');
    [, $side, $company, $worker, $customer, $id, $version] = $argv;
    $result = App\Support\Tenancy\CompanyContext::run($company, function () use ($side, $company, $worker, $customer, $id, $version) {
        $start = Carbon\CarbonImmutable::parse('2026-11-11T10:00:00+01:00');
        [$actor, $action] = $side === 'confirm'
            ? [App\Domain\Actions\Actor::tradesman($company, $worker), new App\Domain\Appointments\Actions\ConfirmAppointment($id, (int) $version)]
            : [Tests\Support\Risk\GateCeiling::under(App\Domain\Actions\Actor::assistant($company), App\Domain\Appointments\Actions\RescheduleForCustomer::class, $customer),
                new App\Domain\Appointments\Actions\RescheduleForCustomer($id, [new App\Support\Time\TimeRange($start, $start->addHour())], (int) $version)];

        return app(App\Domain\Actions\Actions::class)->run($actor, $action, "race:{$side}");
    });
    echo $result->outcome->value;
    PHP;

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

it('změna času a schválení dřívějšího času naráz: platí první, nový čas se starou kartou nepotvrdí', function (string $first, string $second, AppointmentState $state, string $start) {
    $scene = Appointments::scene();
    $id = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $args = [$scene->company->id, $scene->workerId, $scene->customerId, $id, (string) $scene->load($id)->version];
    $owner = DB::connection(Connections::OWNER);
    $lock = "appointment_days:{$scene->company->id}:{$scene->workerId}";
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$lock]);
    $processes = [];
    try {
        foreach ([$first, $second] as $index => $side) {
            $processes[] = AppProcess::start(CHANGE_RACE_SCRIPT, [$side, ...$args]);
            AppProcess::waitUntilBlocked('change_race_test', $index + 1, $processes);
        }
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
    }
    $outcomes = array_map(function (Process $process): string {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));

        return trim($process->getOutput());
    }, $processes);

    $appointment = $scene->load($id);
    expect($outcomes)->toBe(['ok', 'conflict'])
        ->and($appointment->state)->toBe($state)
        ->and(CompanyContext::run($scene->company->id, fn () => $appointment->startsAt()->setTimezone(Appointments::TIMEZONE)->format('H:i')))->toBe($start);
})->with([
    'změna první' => ['change', 'confirm', AppointmentState::AwaitingTradesman, '10:00'],
    'schválení první' => ['confirm', 'change', AppointmentState::Agreed, '09:00'],
]);

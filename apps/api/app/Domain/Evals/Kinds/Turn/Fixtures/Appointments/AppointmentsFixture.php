<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Appointments;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointments;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\FixtureSlots;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Jobs\Job;
use App\Support\Time\TimeRange;
use Closure;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * `fixtures.appointments`: domluvené termíny řemeslníka z `fixtures.member` u zakázek
 * z `fixtures.jobs` (`job` je pořadí zakázky). Řemeslník termín nabídne a zákazník zakázky ho
 * potvrdí, stejnými akcemi jako v aplikaci. `at` je čas relativně k běhu ve formátu PHP
 * (`tomorrow 09:00`, `monday next week 10:00`, `-10 days 09:00`) v pásmu firmy, aby případ
 * platil kdykoli; termín v minulosti je proběhlá návštěva (řemeslník ho smí zapsat i zpětně).
 *
 * ```yaml
 * appointments:
 *   - {job: 0, at: 'tomorrow 09:00', minutes: 60}
 * ```
 */
final readonly class AppointmentsFixture implements Fixture
{
    public function __construct(private Appointments $appointments) {}

    public function name(): string
    {
        return 'appointments';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $appointments = FixtureSlots::parse($config, 'fixtures.appointments');

        return function (TurnWorld $world) use ($appointments): void {
            $worker = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.appointments` potřebují řemeslníka z `fixtures.member`.');

            foreach ($appointments as $appointment) {
                [$jobId, $during] = FixtureSlots::resolve($world, $appointment, 'fixtures.appointments');
                $this->agree($world, $worker, $jobId, $during);
            }
        };
    }

    private function agree(TurnWorld $world, string $worker, string $jobId, TimeRange $during): void
    {
        $customer = $world->read(fn () => Job::query()->findOrFail($jobId)->customer_person_id);
        $held = self::ok($this->appointments->hold(Actor::tradesman($world->companyId, $worker), $jobId, $worker, AppointmentKind::Survey, [$during], self::key()));
        $id = $held->data['appointment_id'] ?? null;
        self::ok($this->appointments->confirm(Actor::customerLink($world->companyId, $customer), is_string($id) ? $id : '', self::key()));
    }

    private static function ok(Result $result): Result
    {
        return $result->ok() ? $result : throw new RuntimeException("Termín z `fixtures.appointments` nešlo domluvit: {$result->outcome->value} {$result->reason}");
    }

    private static function key(): string
    {
        return 'eval:appointment:'.Str::uuid7();
    }
}

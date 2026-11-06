<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Appointments;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointments;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;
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

    /** Klíč posledního potvrzení může volající použít jako značku dokončené dávky v transakci. */
    public function prepare(mixed $config, ?string $completionKey = null): Closure
    {
        $appointments = array_map(function (mixed $value): array {
            $appointment = Shape::map($value, 'fixtures.appointments', ['job', 'at', 'minutes']);
            $at = Shape::string($appointment['at'] ?? null, 'fixtures.appointments.at');
            if (strtotime($at) === false) {
                throw new InvalidArgumentException("`fixtures.appointments.at` „{$at}“ není čas ve formátu PHP.");
            }

            return [
                'job' => Shape::int($appointment['job'] ?? null, 'fixtures.appointments.job', 0, 0) ?? 0,
                'at' => $at,
                'minutes' => Shape::int($appointment['minutes'] ?? null, 'fixtures.appointments.minutes', 1, 60) ?? 60,
            ];
        }, Shape::list($config, 'fixtures.appointments', allowEmpty: false));

        return function (TurnWorld $world) use ($appointments, $completionKey): void {
            $worker = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.appointments` potřebují řemeslníka z `fixtures.member`.');
            $timezone = CompanyContext::run($world->companyId, fn () => Company::current()->timezone->name);

            foreach ($appointments as $index => $appointment) {
                $jobId = $world->seeds->id('jobs', $appointment['job']) ?? throw new RuntimeException("`fixtures.appointments` odkazují na zakázku {$appointment['job']}, kterou `fixtures.jobs` nezaložily.");
                $start = CarbonImmutable::parse($appointment['at'], $timezone);
                $this->agree($world, $worker, $jobId, new TimeRange($start, $start->addMinutes($appointment['minutes'])),
                    $index === array_key_last($appointments) ? $completionKey : null);
            }
        };
    }

    private function agree(TurnWorld $world, string $worker, string $jobId, TimeRange $during, ?string $completionKey): void
    {
        $customer = $world->read(fn () => Job::query()->findOrFail($jobId)->customer_person_id);
        $held = self::ok($this->appointments->hold(Actor::tradesman($world->companyId, $worker), $jobId, $worker, AppointmentKind::Survey, [$during], self::key()));
        $id = $held->data['appointment_id'] ?? null;
        self::ok($this->appointments->confirm(Actor::customerLink($world->companyId, $customer), is_string($id) ? $id : '', $completionKey ?? self::key()));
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

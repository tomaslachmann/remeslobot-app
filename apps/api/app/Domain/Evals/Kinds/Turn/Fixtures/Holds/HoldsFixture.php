<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Holds;

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointments;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Evals\Kinds\Turn\Fixtures\Appointments\FixtureSlots;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Jobs\Job;
use Closure;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * `fixtures.holds`: podržení, která čekají na řemeslníka z `fixtures.member` (#352). Zákazník zakázky z `fixtures.jobs`
 * čas podrží stejnou akcí jako v aplikaci a řemeslník ho ještě nepotvrdil; dvě podržení na týž čas jsou srážka.
 * Čas píše jako `fixtures.appointments` ({@see FixtureSlots}). ID termínů zapíše do seedu světa v pořadí z případu,
 * rozhodnutí na ně odkazuje (`appointment_id: {fixture: holds.0}`).
 *
 * ```yaml
 * holds:
 *   - {job: 0, at: 'wednesday next week 09:00', minutes: 60}
 * ```
 */
final readonly class HoldsFixture implements Fixture
{
    public function __construct(private Appointments $appointments) {}

    public function name(): string
    {
        return 'holds';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $holds = FixtureSlots::parse($config, 'fixtures.holds');

        return function (TurnWorld $world) use ($holds): void {
            $worker = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.holds` potřebují řemeslníka z `fixtures.member`.');

            foreach ($holds as $hold) {
                [$jobId, $during] = FixtureSlots::resolve($world, $hold, 'fixtures.holds');
                $customer = $world->read(fn () => Job::query()->findOrFail($jobId)->customer_person_id);
                $result = $this->appointments->hold(Actor::customerLink($world->companyId, $customer), $jobId, $worker, AppointmentKind::Survey, [$during], 'eval:hold:'.Str::uuid7());
                $id = $result->data['appointment_id'] ?? null;
                if (! $result->ok() || ! is_string($id)) {
                    throw new RuntimeException("Podržení z `fixtures.holds` nešlo založit: {$result->outcome->value} {$result->reason}");
                }
                $world->seeds->add($this->name(), $id);
            }
        };
    }
}

<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\JobSubject;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\Subjects\Job\JobWorldSubject;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use Closure;
use RuntimeException;

/**
 * `fixtures.job_subject`: případ `dossier` běží nad zakázkou z `fixtures.jobs` (hodnota je její pořadí), ne nad
 * místností zákazníka (#1550). Podnět z `fixtures.cue` pak probudí myšlení nad ní. Se zprávami zákazníka ani
 * řemeslníka ho dát nejde: tahy běží nad jedním subjektem.
 *
 * ```yaml
 * job_subject: 0
 * ```
 */
final readonly class JobSubjectFixture implements Fixture
{
    public function name(): string
    {
        return 'job_subject';
    }

    public function opensConversation(): bool
    {
        return true;
    }

    public function prepare(mixed $config): Closure
    {
        $job = Shape::int($config, 'fixtures.job_subject', 0) ?? throw Shape::invalid('fixtures.job_subject', null, 'pořadí zakázky');

        return function (TurnWorld $world) use ($job): void {
            $world->open(new JobWorldSubject($world->seeds->id('jobs', $job) ?? throw new RuntimeException("`fixtures.job_subject` odkazuje na zakázku {$job}, která v `fixtures.jobs` není.")));
        };
    }
}

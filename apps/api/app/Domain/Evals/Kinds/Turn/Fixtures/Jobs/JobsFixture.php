<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Jobs;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\PersonLookup;
use App\Support\Tenancy\CompanyContext;
use Closure;
use LogicException;
use RuntimeException;

/**
 * `fixtures.jobs`: zakázky lidí z `fixtures.people` (zákazník podle telefonu), třeba aby parťák měl
 * co číst čtecími nástroji subjektu (#345, část 4c). Zakládá je `CreateJob` za systém, tedy jako
 * poptávku. ID zakázek zapíše do seedu světa v pořadí z případu, trajektorie na ně odkazuje
 * (`job_id: {fixture: jobs.0}`).
 *
 * ```yaml
 * jobs:
 *   - {phone: '+420777123456', title: Oprava kotle}
 * ```
 */
final readonly class JobsFixture implements Fixture
{
    public function __construct(
        private Actions $actions,
        private PersonLookup $people,
    ) {}

    public function name(): string
    {
        return 'jobs';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $jobs = array_map(function (mixed $value): array {
            $job = Shape::map($value, 'fixtures.jobs', ['phone', 'title']);

            return [
                'phone' => Shape::string($job['phone'] ?? null, 'fixtures.jobs.phone'),
                'title' => Shape::string($job['title'] ?? null, 'fixtures.jobs.title'),
            ];
        }, Shape::list($config, 'fixtures.jobs', allowEmpty: false));

        return function (TurnWorld $world) use ($jobs): void {
            foreach ($jobs as $job) {
                try {
                    $personId = CompanyContext::run($world->companyId, fn () => $this->people->byIdentifier('phone', $job['phone'])?->id);
                } catch (InvalidIdentifier $invalid) {
                    throw new RuntimeException("Telefon zakázky z `fixtures.jobs` není platný: {$invalid->getMessage()}", previous: $invalid);
                }
                if ($personId === null) {
                    throw new RuntimeException("Zakázka z `fixtures.jobs` nemá zákazníka s telefonem {$job['phone']} z `fixtures.people`.");
                }
                $result = $this->actions->run(Actor::system($world->companyId), new CreateJob($personId, $job['title']));

                if (! $result->ok()) {
                    throw new RuntimeException("Zakázku z `fixtures.jobs` nešlo založit: {$result->reason}");
                }
                $jobId = $result->data['job_id'] ?? null;
                $world->seeds->add($this->name(), is_string($jobId) ? $jobId : throw new LogicException('CreateJob nevrátil `job_id`.'));
            }
        };
    }
}

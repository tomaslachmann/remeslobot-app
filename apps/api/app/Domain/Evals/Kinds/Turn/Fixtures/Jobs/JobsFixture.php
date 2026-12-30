<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Jobs;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\People\SeededPeople;
use App\Domain\Evals\Kinds\Turn\Fixtures\SeedTime;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\JobStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Closure;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

/**
 * `fixtures.jobs`: zakázky lidí z `fixtures.people` (zákazník podle telefonu), třeba aby parťák měl
 * co číst čtecími nástroji subjektu (#345, část 4c). Zakládá je `CreateJob` za systém, tedy jako
 * poptávku. ID zakázek zapíše do seedu světa v pořadí z případu, trajektorie na ně odkazuje
 * (`job_id: {fixture: jobs.0}`). Volitelná `address` je místo realizace, jak ho zákazník řekl: zapíše ho `SetJobSite`
 * za systém jako neověřené (geocoding je v evalu falešný).
 *
 * Volitelný `status` (hodnota {@see JobStatus}) založí zakázku rovnou v jiném stavu než poptávka; to smí jen řemeslník,
 * proto potřebuje `fixtures.member`. `at` je chvíle založení ({@see SeedTime}). Hodně zakázek nese jeden záznam: `count`
 * jich založí tolik, `{n}` v názvu je pořadí od jedné a `every` rozestup od `at`.
 *
 * ```yaml
 * jobs:
 *   - {phone: '+420777123456', title: Oprava kotle, address: 'Lipová 12, Brno'}
 *   - {phone: '+420777123456', title: 'Byt {n}: výměna baterie', status: completed, at: '-50 months', count: 49, every: 1 month}
 * ```
 */
final readonly class JobsFixture implements Fixture
{
    public function __construct(
        private Actions $actions,
        private SeededPeople $people,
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
        $jobs = array_merge(...array_map(self::entry(...), Shape::list($config, 'fixtures.jobs', allowEmpty: false)));

        return function (TurnWorld $world) use ($jobs): void {
            foreach ($jobs as $job) {
                $personId = $this->people->idByPhone($world, $job['phone'], 'zakázky z `fixtures.jobs`');
                if ($personId === null) {
                    throw new RuntimeException("Zakázka z `fixtures.jobs` nemá zákazníka s telefonem {$job['phone']} z `fixtures.people`.");
                }
                $result = SeedTime::during($job['at'], fn () => $this->actions->run(self::creator($world, $job['status']), new CreateJob($personId, $job['title'], status: $job['status'])));

                if (! $result->ok()) {
                    throw new RuntimeException("Zakázku z `fixtures.jobs` nešlo založit: {$result->reason}");
                }
                $jobId = $result->data['job_id'] ?? null;
                $jobId = is_string($jobId) ? $jobId : throw new LogicException('CreateJob nevrátil `job_id`.');
                if ($job['address'] !== '' && ! $this->actions->run(Actor::system($world->companyId), new SetJobSite($jobId, $job['address']))->ok()) {
                    throw new RuntimeException("Místo zakázky z `fixtures.jobs` nešlo zapsat: {$job['address']}");
                }
                $world->seeds->add($this->name(), $jobId);
            }
        };
    }

    /**
     * Zakázky jednoho záznamu: jedna, nebo `count` s pořadím v názvu a rozestupem `every`.
     *
     * @return list<array{phone: string, title: string, address: string, status: JobStatus|null, at: CarbonImmutable|null}>
     */
    private static function entry(mixed $value): array
    {
        $job = Shape::map($value, 'fixtures.jobs', ['phone', 'title', 'address', 'status', 'at', 'count', 'every']);
        $title = Shape::string($job['title'] ?? null, 'fixtures.jobs.title');
        $status = isset($job['status']) ? Shape::string($job['status'], 'fixtures.jobs.status') : null;
        $at = SeedTime::parse($job['at'] ?? null, 'fixtures.jobs.at');
        $count = Shape::int($job['count'] ?? null, 'fixtures.jobs.count', 1, 1) ?? 1;
        $every = isset($job['every']) ? CarbonInterval::make(Shape::string($job['every'], 'fixtures.jobs.every')) ?? throw Shape::invalid('fixtures.jobs.every', $job['every'], 'délka jako `1 month`') : null;
        if ($every !== null && $at === null) {
            throw new InvalidArgumentException('`fixtures.jobs.every` potřebuje `fixtures.jobs.at`: rozestup se počítá od něj.');
        }

        return array_map(fn (int $index): array => [
            'phone' => Shape::string($job['phone'] ?? null, 'fixtures.jobs.phone'),
            'title' => str_replace('{n}', (string) ($index + 1), $title),
            'address' => Shape::optionalString($job['address'] ?? null, 'fixtures.jobs.address'),
            'status' => $status === null ? null : JobStatus::tryFrom($status) ?? throw Shape::invalid('fixtures.jobs.status', $status, implode(', ', array_column(JobStatus::cases(), 'value'))),
            'at' => $every === null ? $at : $at->add($every->copy()->multiply($index)),
        ], range(0, $count - 1));
    }

    /** Poptávku zakládá systém, jiný počáteční stav smí jen řemeslník. */
    private static function creator(TurnWorld $world, ?JobStatus $status): Actor
    {
        return $status === null
            ? Actor::system($world->companyId)
            : Actor::tradesman($world->companyId, $world->seeds->id('member', 0) ?? throw new RuntimeException('Zakázka z `fixtures.jobs` se stavem potřebuje řemeslníka z `fixtures.member`.'));
    }
}

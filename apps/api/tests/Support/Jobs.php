<?php

namespace Tests\Support;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobSource;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Harness pro testy zakázek: akce za firmu přes `Actions::run` a čtení v jejím kontextu.
 */
final class Jobs
{
    public static function run(Company $company, Action $action, ?string $key = null): Result
    {
        return app(Actions::class)->run(Actor::system($company->id), $action, $key);
    }

    public static function create(
        Company $company,
        string $customerPersonId,
        string $title = 'Koupelna Nováková',
        ?string $jobSiteAddress = null,
        JobSource $source = JobSource::Manual,
        ?string $key = null,
    ): string {
        $result = self::run($company, new CreateJob($customerPersonId, $title, $jobSiteAddress, $source), $key);

        return self::string($result->data['job_id'] ?? null);
    }

    public static function load(Company $company, string $jobId): Job
    {
        return CompanyContext::run($company->id, fn () => Job::query()->with('contacts')->findOrFail($jobId));
    }

    public static function count(Company $company, string $table = 'jobs'): int
    {
        return CompanyContext::run($company->id, fn () => DB::table($table)->count());
    }

    /**
     * @return list<array{type: string, aggregate_id: string, payload: array<string, mixed>}>
     */
    public static function events(Company $company, string $prefix = 'job.'): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('domain_events')
            ->where('type', 'like', $prefix.'%')
            ->orderBy('seq')
            ->get(['type', 'aggregate_id', 'payload'])
            ->map(fn (object $event) => ['type' => $event->type, 'aggregate_id' => $event->aggregate_id, 'payload' => json_decode($event->payload, true)])
            ->all());
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : throw new \UnexpectedValueException('Akce nevrátila ID zakázky.');
    }
}

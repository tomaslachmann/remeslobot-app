<?php

namespace Tests\Support;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobSite;
use App\Domain\Jobs\JobSources;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Harness pro testy zakázek: akce za firmu přes `Actions::run` a čtení v jejím kontextu.
 */
final class Jobs
{
    public static function run(Company $company, Action $action, ?string $key = null, ?Actor $actor = null): Result
    {
        return CompanyActions::run($company, $action, $key, $actor);
    }

    /** Akce za uživatele firmy (řemeslníka), ne za systém. */
    public static function asTradesman(Company $company, Action $action): Result
    {
        return self::run($company, $action, actor: Actor::tradesman($company->id, (string) Str::uuid7()));
    }

    public static function create(
        Company $company,
        string $customerPersonId,
        string $title = 'Koupelna Nováková',
        ?string $jobSiteAddress = null,
        string $source = JobSources::MANUAL,
        ?string $key = null,
    ): string {
        $result = self::run($company, new CreateJob($customerPersonId, $title, JobSite::fromText($jobSiteAddress), $source), $key);

        return CompanyActions::string($result->data['job_id'] ?? null, 'Akce nevrátila ID zakázky.');
    }

    public static function load(Company $company, string $jobId): Job
    {
        return CompanyContext::run($company->id, fn () => Job::query()->with('contacts')->findOrFail($jobId));
    }

    public static function count(Company $company, string $table = 'jobs'): int
    {
        return CompanyActions::count($company, $table);
    }

    /**
     * @return list<array{type: string, aggregate_id: string, payload: array<string, mixed>}>
     */
    public static function events(Company $company, string $prefix = 'job.'): array
    {
        return CompanyActions::events($company, $prefix);
    }
}

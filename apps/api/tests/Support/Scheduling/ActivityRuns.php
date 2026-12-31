<?php

namespace Tests\Support\Scheduling;

use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Scheduling\ActivityPlan;
use App\Domain\Scheduling\ActivityPlanner;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;

/** Pravidelné činnosti v testu (#2533): minuta plánovače a co má firma v plánu. */
final class ActivityRuns
{
    /** Minuta plánovače jako v provozu: worker nejdřív zpracuje události, pak příkaz pustí splatné činnosti. */
    public static function minute(): void
    {
        app(EventConsumers::class)->run();
        test()->artisan('activities:run-due')->assertSuccessful();
    }

    /** Naplánuje firmu bez workeru událostí: test v jedné transakci (`RefreshDatabase`) by konzumentům nic neukázal. */
    public static function plan(Company $company): void
    {
        app(ActivityPlanner::class)->replan($company->id);
    }

    /** @return array<string, array{string, string}> činnost → [období, čas příštího běhu v pásmu firmy] */
    public static function planned(Company $company): array
    {
        return CompanyContext::run($company->id, fn (): array => ActivityPlan::query()->orderBy('activity')->get()
            ->mapWithKeys(fn (ActivityPlan $plan): array => [$plan->activity => [$plan->scheduled_for, IsoTimeRange::instantIn($plan->run_at, $company->timezone)]])->all());
    }
}

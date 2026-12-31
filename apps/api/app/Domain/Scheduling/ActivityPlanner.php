<?php

namespace App\Domain\Scheduling;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Scheduling\Actions\PlanActivity;
use App\Domain\Scheduling\Activities\PlannedRun;
use App\Domain\Scheduling\Activities\ScheduledActivities;
use App\Domain\Scheduling\Activities\ScheduledActivity;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Plán pravidelných činností firmy: jeden řádek na činnost s obdobím a časem příštího běhu ({@see ActivityPlan}).
 * Činnosti se liší jen modulem ({@see ScheduledActivity}).
 */
final readonly class ActivityPlanner
{
    public function __construct(private ScheduledActivities $activities, private Actions $actions) {}

    /** Přepočítá plán všech činností firmy podle dnešních dohod a kalendáře. */
    public function replan(string $companyId): void
    {
        CompanyContext::run($companyId, function () use ($companyId): void {
            foreach ($this->activities->all() as $activity) {
                $plan = self::locked($activity->name());
                $since = $plan === null ? null : LocalDate::fromString($plan->scheduled_for);
                $this->write($companyId, $activity, $plan, $activity->next(CarbonImmutable::now(), $since));
            }
        });
    }

    /**
     * Pustí činnost, na kterou přišel čas, a zapíše další termín, obojí v jedné transakci. Dohodu i čas zjistí znovu:
     * vypnutá činnost přijde o řádek, posunutá jen dostane nový čas. Zámek řádku pustí jen jeden běh; po chybě zůstane
     * termín, na který řádek posunul výběr ({@see RunDueActivitiesCommand}), a období se zkusí znovu.
     */
    public function run(string $companyId, string $name): void
    {
        CompanyContext::run($companyId, function () use ($companyId, $name): void {
            $plan = self::locked($name);
            if ($plan === null) {
                return;
            }
            $activity = $this->activities->get($name);
            $now = CarbonImmutable::now();
            $next = $activity->next($now, LocalDate::fromString($plan->scheduled_for));
            if ($next !== null && $next->at <= $now) {
                if (! $activity->run($next->for, $now)) {
                    return;
                }
                $next = $activity->next($now, $next->for->next());
            }
            $this->write($companyId, $activity, $plan, $next);
        });
    }

    private static function locked(string $activity): ?ActivityPlan
    {
        return ActivityPlan::query()->where('activity', $activity)->lockForUpdate()->first();
    }

    private function write(string $companyId, ScheduledActivity $activity, ?ActivityPlan $plan, ?PlannedRun $next): void
    {
        $unchanged = $next === null ? $plan === null : $plan?->scheduled_for === (string) $next->for && $plan->run_at->equalTo($next->at);
        if ($unchanged) {
            return;
        }
        $command = new PlanActivity($activity->name(), $next === null ? null : (string) $next->for, $next?->at->toIso8601ZuluString());
        $result = $this->actions->run(Actor::system($companyId), $command);
        if (! $result->ok()) {
            throw new RuntimeException("Příští běh činnosti {$activity->name()} se nezapsal: {$result->reason}");
        }
    }
}

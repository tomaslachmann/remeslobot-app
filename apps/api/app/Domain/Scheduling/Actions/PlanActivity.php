<?php

namespace App\Domain\Scheduling\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Scheduling\ActivityPlan;
use App\Domain\Scheduling\ActivityPlanner;

/** Zapíše příští běh činnosti firmy, nebo řádek smaže, když žádný není. Co a kdy, počítá {@see ActivityPlanner}. */
final readonly class PlanActivity implements Action, Free
{
    /**
     * @param  string|null  $scheduledFor  období běhu (`Y-m-d`); `null` = činnost příští běh nemá
     * @param  string|null  $runAt  od kdy smí běžet, ISO 8601
     */
    public function __construct(public string $activity, public ?string $scheduledFor, public ?string $runAt) {}

    /** @return array{} */
    public function handle(ActionContext $context): array
    {
        if ($this->scheduledFor === null) {
            ActivityPlan::query()->where('activity', $this->activity)->delete();
        } else {
            ActivityPlan::query()->updateOrCreate(['activity' => $this->activity], ['scheduled_for' => $this->scheduledFor, 'run_at' => $this->runAt]);
        }

        return [];
    }
}

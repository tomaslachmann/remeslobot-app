<?php

namespace App\Domain\Scheduling;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Jeden běh činnosti firmy ({@see ActivityPlanner::run()}). Po chybě ho znovu zařadí výběr splatných, ne fronta. */
final class RunActivity implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $companyId, public string $activity) {}

    public function handle(ActivityPlanner $planner): void
    {
        $planner->run($this->companyId, $this->activity);
    }
}

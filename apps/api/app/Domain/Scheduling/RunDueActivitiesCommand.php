<?php

namespace App\Domain\Scheduling;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Zařadí do fronty činnosti, na které přišel čas ({@see RunActivity}). Výběr je funkce `scheduled_activities_take`: přes
 * všechny firmy, řádky zamčené jiným během přeskočí a vybraným posune `run_at` o {@see self::RETRY_MINUTES} minut. Tentýž
 * řádek tak nevyberou dva příkazy a ten, jehož job spadne nebo se ztratí, přijde na řadu znovu a ostatní nezdrží.
 */
final class RunDueActivitiesCommand extends Command
{
    private const int BATCH = 500;

    private const int RETRY_MINUTES = 15;

    protected $signature = 'activities:run-due';

    protected $description = 'Pustí pravidelné činnosti firem, na které přišel čas';

    public function handle(): int
    {
        $now = CarbonImmutable::now();
        $failed = false;

        do {
            /** @var list<object{company_id: string, activity: string}> $due */
            $due = DB::select('select company_id, activity from scheduled_activities_take(?, ?, ?)', [$now->toIso8601ZuluString('microsecond'), $now->addMinutes(self::RETRY_MINUTES)->toIso8601ZuluString(), self::BATCH]);
            foreach ($due as $row) {
                try {
                    Bus::dispatch(new RunActivity($row->company_id, $row->activity));
                } catch (Throwable $error) {
                    report($error);
                    $failed = true;
                }
            }
        } while (count($due) === self::BATCH);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

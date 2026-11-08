<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\WakeCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Založí porady dne a probudí zralé podněty přes akce v kontextu příslušné firmy. */
final class CuesCommand extends Command
{
    protected $signature = 'assistant:cues {--limit=500 : Nejvýš tolik kandidátů na probuzení v jednom běhu}';

    protected $description = 'Naplánuje porady a probudí zralé podněty Báry';

    public function handle(Actions $actions, Briefings $briefings): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $now = now()->toImmutable();
        $before = $now->toIso8601ZuluString('microsecond');
        $failed = false;
        $after = null;

        do {
            /** @var list<object{company_id: string}> $companies */
            $companies = DB::select('select company_id from assistant_briefing_companies(?, ?, ?, ?)', [$before, $after, Briefings::perDay(), $limit]);
            foreach ($companies as $row) {
                $after = $row->company_id;
                try {
                    CompanyContext::run($after, function () use ($after, $actions, $briefings, $now): void {
                        foreach ($briefings->forToday($now) as $record) {
                            $actions->run(Actor::system($after), $record);
                        }
                    });
                } catch (Throwable $error) {
                    report($error);
                    $failed = true;
                }
            }
        } while (count($companies) === $limit);

        foreach (AssistantCue::dueForWake($now, $limit) as $row) {
            try {
                $actions->run(Actor::system($row->company_id), new WakeCue($row->id));
            } catch (Throwable $error) {
                report($error);
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

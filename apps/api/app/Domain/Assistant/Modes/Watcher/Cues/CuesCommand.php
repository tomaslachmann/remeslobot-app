<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\WakeCue;
use Illuminate\Console\Command;
use Throwable;

/** Probudí zralé podněty, i porady, přes akce v kontextu příslušné firmy. */
final class CuesCommand extends Command
{
    protected $signature = 'assistant:cues {--limit=500 : Nejvýš tolik kandidátů na probuzení v jednom běhu}';

    protected $description = 'Probudí zralé podněty Báry';

    public function handle(Actions $actions): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $now = now()->toImmutable();
        $failed = false;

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

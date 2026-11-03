<?php

namespace App\Domain\Files\Internal;

use App\Domain\Actions\Actor;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Storage\LocalObjectStore;
use App\Domain\Files\Internal\Storage\ObjectStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Obnoví dokončené zápisy a výmazy; neúplné vstupy počkají na opakovaný upload. */
final class RecoverCommand extends Command
{
    protected $signature = 'files:recover {--minutes=15} {--limit=100}';

    protected $description = 'Obnoví nedokončené operace souborů';

    public function handle(Files $files, ObjectStore $store): int
    {
        $minutes = max(1, (int) $this->option('minutes'));
        $limit = max(1, min(500, (int) $this->option('limit')));
        /** @var list<object{company_id: string, object_id: string}> $rows */
        $rows = DB::select('select company_id, object_id from files_recovery_due(?, ?)', [now()->subMinutes($minutes), $limit]);
        $done = 0;
        foreach ($rows as $row) {
            $actor = Actor::system($row->company_id);
            try {
                if ($files->recover($actor, $row->object_id)) {
                    $done++;

                    continue;
                }
            } catch (Throwable $e) {
                report($e);
            }
            try {
                $files->deferRecovery($actor, $row->object_id);
            } catch (Throwable $e) {
                report($e);
            }
        }
        if ($store instanceof LocalObjectStore) {
            $store->cleanupTemporaryFiles(now()->subDay()->getTimestamp());
        }
        $this->info("Obnovené operace souborů: {$done} z ".count($rows));

        return self::SUCCESS;
    }
}

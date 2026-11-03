<?php

namespace App\Domain\Events\Internal\Blocked;

use App\Domain\Events\EventConsumers;
use Illuminate\Console\Command;

/** Provozní přehled bez payloadu události a osobních údajů. */
final class ListBlockedCommand extends Command
{
    protected $signature = 'events:blocked {--limit=100} {--offset=0}';

    protected $description = 'Provozní přehled odstavených konzumentů po firmách';

    public function handle(EventConsumers $consumers): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $offset = max(0, (int) $this->option('offset'));
        $rows = array_map(fn (object $row) => [
            $row->consumer, $row->company_id, $row->event_id ?? '-', $row->failed_seq, $row->failures, $row->status, $row->retry_at ?? '-',
        ], $consumers->blocked($limit, $offset));
        $this->table(['Konzument', 'Firma', 'ID události', 'Pořadí', 'Selhání', 'Stav', 'Další pokus'], $rows);

        return self::SUCCESS;
    }
}

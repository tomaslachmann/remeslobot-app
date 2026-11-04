<?php

namespace Tests\Support\Errors;

use App\Domain\Files\FileRejected;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Job, ze kterého unikne odmítnutí, jako když `Files::recordScan` v antivirové kontrole selže. */
final class RejectingJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        throw new FileRejected(FileRejected::INVALID_SCAN, 'Kontrolovat lze jen dokončený soubor.');
    }
}

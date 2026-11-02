<?php

namespace Tests\Support\Queue;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Timeout;

/**
 * Job, který by běžel déle, než fronta čeká před dalším pokusem (`retry_after`).
 */
#[Timeout(600)]
final class OverlongJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}
}

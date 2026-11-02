<?php

namespace Tests\Support\Queue;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Job s vlastním timeoutem, který se do `retry_after` vejde.
 */
final class ShortJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    public function handle(): void {}
}

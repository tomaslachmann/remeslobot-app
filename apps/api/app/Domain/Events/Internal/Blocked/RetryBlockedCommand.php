<?php

namespace App\Domain\Events\Internal\Blocked;

use App\Domain\Events\EventConsumers;
use Illuminate\Console\Command;

final class RetryBlockedCommand extends Command
{
    protected $signature = 'events:retry {consumer} {company}';

    protected $description = 'Naplánuje opakování odstaveného konzumenta pro firmu';

    public function handle(EventConsumers $consumers): int
    {
        $consumer = $this->argument('consumer');
        $company = $this->argument('company');
        if (! $consumers->retry($consumer, $company)) {
            $this->error('Odstavený konzument firmy nebyl nalezen.');

            return self::FAILURE;
        }
        $this->info('Opakování je naplánované.');

        return self::SUCCESS;
    }
}

<?php

namespace App\Domain\Events\Internal;

use App\Domain\Events\EventConsumers;
use Illuminate\Console\Command;

/**
 * Worker konzumentů logu událostí. Běží trvale vedle API (`php artisan events:work`);
 * když není co zpracovat, chvíli počká. Ukončit ho jde kdykoli: každá událost je vlastní
 * transakce, takže přerušená se vrátí a zpracuje znovu (EventConsumers).
 */
final class WorkCommand extends Command
{
    protected $signature = 'events:work
        {--once : zpracuje všechno, co je, a skončí}
        {--sleep=1 : kolik sekund čekat, když není co zpracovat}
        {--batch=100 : kolik událostí nejvýš předat jednomu konzumentovi naráz}';

    protected $description = 'Pouští konzumenty logu událostí';

    public function handle(EventConsumers $consumers): int
    {
        $once = $this->option('once') === true;

        do {
            $processed = $consumers->run($this->positive('batch'));

            if ($processed === 0 && ! $once) {
                sleep($this->positive('sleep'));
            }
        } while (! $once || $processed > 0);

        return self::SUCCESS;
    }

    private function positive(string $option): int
    {
        $value = $this->option($option);

        return is_numeric($value) ? max(1, (int) $value) : 1;
    }
}

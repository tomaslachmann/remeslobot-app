<?php

namespace App\Domain\Events\Internal;

use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Support\Database\Wakeup;
use Illuminate\Console\Command;

/**
 * Worker konzumentů logu událostí. Běží trvale vedle API (`php artisan events:work`); když
 * není co zpracovat, čeká, až ho commit nové události probudí ({@see Wakeup}), nejvýš `--sleep`
 * sekund. Ukončit ho jde kdykoli: každá událost je vlastní transakce, takže přerušená se vrátí
 * a zpracuje znovu (EventConsumers).
 */
final class WorkCommand extends Command
{
    protected $signature = 'events:work
        {--once : zpracuje všechno, co je, a skončí}
        {--sleep=1 : nejdéle kolik sekund čekat na probuzení, když není co zpracovat}
        {--batch=100 : kolik událostí nejvýš předat jednomu konzumentovi naráz}';

    protected $description = 'Pouští konzumenty logu událostí';

    public function handle(EventConsumers $consumers): int
    {
        $once = $this->option('once') === true;

        do {
            $processed = $consumers->run($this->positive('batch'));

            if ($processed === 0 && ! $once) {
                // Událost pod hranicí čtení ještě nemusí být vidět (Cursor): tu dožene polling.
                Wakeup::wait(EventLog::CHANNEL, $this->positive('sleep'));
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

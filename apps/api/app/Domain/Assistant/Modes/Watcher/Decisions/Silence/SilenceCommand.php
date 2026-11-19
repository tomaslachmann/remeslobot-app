<?php

namespace App\Domain\Assistant\Modes\Watcher\Decisions\Silence;

use Illuminate\Console\Command;

/** Vypíše podíl tahů Hlídače, které skončily `stay_silent`, po druhu podnětu (#1138). Jen čte. */
final class SilenceCommand extends Command
{
    protected $signature = 'assistant:silence {--days=30 : Za kolik posledních dní firmy se tahy počítají}';

    protected $description = 'Podíl myslících tahů, které skončily mlčením (stay_silent), po druhu podnětu. Jen čte. Tah s víc druhy podnětů se počítá u každého z nich, takže součet tahů může být vyšší než počet tahů. Okno dnů je v časové zóně aplikace.';

    public function handle(): int
    {
        $since = now()->subDays(max(1, (int) $this->option('days')))->toDateString();

        $this->table(
            ['Druh podnětu', 'Tahy', 'Mlčení', 'Bez rozhodnutí', 'Podíl mlčení'],
            array_map(fn (array $row) => [$row['cue_kind'], $row['turns'], $row['silent'], $row['no_decision'], sprintf('%.1f %%', $row['share'] * 100)], SilenceByCueKind::since($since)),
        );

        $this->line('Tah s víc druhy podnětů se počítá u každého z nich; okno je v zóně aplikace.');

        return self::SUCCESS;
    }
}

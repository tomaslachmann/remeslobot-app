<?php

namespace App\Domain\Ai\Internal\Spending\Rates;

use App\Domain\Ai\Internal\Spending\Rates\Sources\UsdRateSource;
use App\Domain\Ai\Internal\Spending\SpendAlarms;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Stáhne denní kurz USD z ČNB a uloží ho s dnem platnosti (#1117). Plánuje se jednou denně po
 * vyhlášení lístku; opakované spuštění téhož dne nic nezdvojí ({@see UsdRates::store()}). Když
 * stažení selže, dostane provozovatel alarm a převod útraty bere poslední známý kurz.
 */
final class FetchUsdRateCommand extends Command
{
    /** Pásmo ČNB: den lístku je pražský den. */
    public const string TIMEZONE = 'Europe/Prague';

    protected $signature = 'ai:fetch-usd-rate';

    protected $description = 'Stáhne dnešní kurz USD z ČNB pro převod útraty za model na koruny.';

    public function handle(UsdRateSource $source, UsdRates $rates): int
    {
        $today = LocalDate::fromString(CarbonImmutable::now(self::TIMEZONE)->toDateString());

        try {
            $rate = $source->published($today);
        } catch (Throwable $e) {
            SpendAlarms::exchangeRateNotFetched($today, $e);
            $this->components->error('Kurz USD z ČNB se nepodařilo stáhnout.');

            return self::FAILURE;
        }

        $stored = $rates->store($rate);
        $this->components->info(sprintf('Kurz USD pro %s %s.', $rate->validOn, $stored ? 'uložen' : 'už byl uložený'));

        return self::SUCCESS;
    }
}

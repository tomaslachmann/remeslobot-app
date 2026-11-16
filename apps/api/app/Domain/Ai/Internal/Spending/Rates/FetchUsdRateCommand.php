<?php

namespace App\Domain\Ai\Internal\Spending\Rates;

use App\Domain\Ai\Internal\Spending\Rates\Sources\UsdRateSource;
use App\Domain\Ai\Internal\Spending\SpendAlarms;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Throwable;
use UnexpectedValueException;

/**
 * Stáhne denní kurz USD z ČNB, ověří jeho věrohodnost a uloží ho s dnem platnosti (#1117).
 * Plánuje se po vyhlášení lístku a ještě jednou později; opakované spuštění nic nezdvojí
 * ({@see UsdRates::store()}). Uložený kurz aplikace už nezmění, proto se kurz mimo pásmo
 * z konfigurace nebo s nečekaným dnem neuloží. Každé selhání jde do alarmu provozovateli
 * a převod útraty do té doby bere poslední známý kurz. `--day` doplní starší den.
 */
final class FetchUsdRateCommand extends Command
{
    /** Pásmo ČNB: den lístku je pražský den. */
    public const string TIMEZONE = 'Europe/Prague';

    protected $signature = 'ai:fetch-usd-rate
        {--day= : den lístku Y-m-d (výchozí dnešek v Praze); doplní starší den}';

    protected $description = 'Stáhne kurz USD z ČNB pro převod útraty za model na koruny.';

    public function handle(UsdRateSource $source, UsdRates $rates, HolidayCalendar $holidays): int
    {
        $today = LocalDate::fromString(CarbonImmutable::now(self::TIMEZONE)->toDateString());
        $day = $this->option('day');
        try {
            $asked = is_string($day) ? LocalDate::fromString($day) : $today;
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        try {
            $rate = $source->published($asked);
            self::assertPlausible($rate, $asked, $today);
            $stored = $rates->store($rate);
        } catch (Throwable $e) {
            SpendAlarms::exchangeRateNotFetched($asked, $e);
            $this->components->error('Kurz USD z ČNB se nepodařilo stáhnout nebo uložit.');

            return self::FAILURE;
        }

        // Pracovní den bez dnešního lístku: ČNB ho zatím nevyhlásila nebo API vrací starý.
        if ($day === null && (string) $rate->validOn !== (string) $today && $today->dayOfWeek() <= 5 && ! $holidays->isHoliday($today)) {
            SpendAlarms::exchangeRateStale($today, $rate->validOn);
        }
        $this->components->info(sprintf('Kurz USD pro %s %s.', $rate->validOn, $stored ? 'uložen' : 'už byl uložený'));

        return self::SUCCESS;
    }

    /**
     * Kurz v pásmu `ai.exchange_rate.crowns_per_usd` a den platnosti nejvýš dotazovaný den
     * (a ne v budoucnu), nejvýš `ai.exchange_rate.max_age_days` před ním.
     */
    private static function assertPlausible(UsdRate $rate, LocalDate $asked, LocalDate $today): void
    {
        if (! $rate->withinCrownsPerUsd(Config::integer('ai.exchange_rate.crowns_per_usd.min'), Config::integer('ai.exchange_rate.crowns_per_usd.max'))) {
            throw new UnexpectedValueException('Kurz USD je mimo pásmo věrohodnosti.');
        }
        $oldest = LocalDate::fromString(gmdate('Y-m-d', $asked->utcMidnight() - Config::integer('ai.exchange_rate.max_age_days') * 86400));
        if ($rate->validOn->compare($asked) > 0 || $rate->validOn->compare($today) > 0 || $rate->validOn->compare($oldest) < 0) {
            throw new UnexpectedValueException('Den platnosti kurzu USD neodpovídá dotazovanému dni.');
        }
    }
}

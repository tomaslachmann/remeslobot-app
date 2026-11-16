<?php

namespace App\Domain\Ai\Internal\Spending\Rates\Sources\Cnb;

use App\Domain\Ai\Internal\Spending\Rates\Sources\UsdRateSource;
use App\Domain\Ai\Internal\Spending\Rates\UsdRate;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use UnexpectedValueException;

/**
 * Denní kurzovní lístek ČNB přes veřejné API bez klíče (`exrates/daily`). Na den bez lístku
 * (víkend, svátek, před 14:30) ČNB vrátí poslední vyhlášený s jeho `validFor`.
 */
final readonly class CnbUsdRateSource implements UsdRateSource
{
    private const string CURRENCY = 'USD';

    /** Kurz na lístku má tři desetinná místa: v tisícinách koruny je celé číslo. */
    private const int MILLIS = 1000;

    public function published(LocalDate $day): UsdRate
    {
        $rates = Http::baseUrl(Config::string('ai.exchange_rate.cnb.base_url'))
            ->acceptJson()
            ->connectTimeout(Config::integer('ai.exchange_rate.cnb.connect_timeout'))
            ->timeout(Config::integer('ai.exchange_rate.cnb.timeout'))
            ->retry(3, 1000)
            ->get('exrates/daily', ['date' => (string) $day, 'lang' => 'EN'])
            ->json('rates');

        foreach (is_array($rates) ? $rates : [] as $rate) {
            if (is_array($rate) && ($rate['currencyCode'] ?? null) === self::CURRENCY) {
                return self::rate($rate);
            }
        }

        throw new UnexpectedValueException('Lístek ČNB nemá kurz USD.');
    }

    /**
     * @param  array<mixed>  $rate
     */
    private static function rate(array $rate): UsdRate
    {
        $validFor = $rate['validFor'] ?? null;
        $amount = $rate['amount'] ?? null;
        $value = $rate['rate'] ?? null;
        if (! is_string($validFor) || ! is_int($amount) || ! is_int($value) && ! is_float($value)) {
            throw new UnexpectedValueException('Kurz USD na lístku ČNB nemá čekaný tvar.');
        }

        return new UsdRate(LocalDate::fromString($validFor), $amount, (int) round($value * self::MILLIS));
    }
}

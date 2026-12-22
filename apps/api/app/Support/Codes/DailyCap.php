<?php

namespace App\Support\Codes;

use App\Support\Logging\ThrottledAlert;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Globální denní strop odeslaných jednorázových kódů jednoho kanálu pro celou platformu (rozhodnutí zakladatele v #13).
 * Počítá jen kódy, které opravdu odejdou. Výši čte z konfigurace, klíč a znění upozornění dodá kanál.
 * Při vyčerpání dostane upozornění jen provozovatel, jednou za den ({@see self::alert()}).
 *
 * Zápočet ({@see self::take()}) smí běžet v transakci volajícího: při rollbacku se vrátí s ní, takže se počítá jen kód,
 * který opravdu odchází. Upozornění ne: jeho značku by rollback vrátil a log by se psal při každém odmítnutí.
 */
final readonly class DailyCap
{
    private const int DAY_SECONDS = 86400;

    /**
     * @param  string  $name  předpona klíčů počítadla a upozornění
     * @param  string  $setting  klíč konfigurace s výší stropu
     * @param  string  $exhausted  znění upozornění provozovateli
     */
    public function __construct(private string $name, private string $setting, private string $exhausted) {}

    /** Započítá jeden kód; `false` = strop je vyčerpaný, kód nesmí odejít a volající zavolá {@see self::alert()}. */
    public function take(): bool
    {
        if (RateLimiter::tooManyAttempts($this->key(), $this->max())) {
            return false;
        }
        RateLimiter::hit($this->key(), self::DAY_SECONDS);

        return true;
    }

    /** Upozorní provozovatele na vyčerpaný strop, jednou za den. Volá se mimo transakci. */
    public function alert(): void
    {
        ThrottledAlert::critical("{$this->name}-limit-alert:".now()->toDateString(), self::DAY_SECONDS, $this->exhausted, ['limit' => $this->max()]);
    }

    /** Za kolik sekund strop zase pustí kód. */
    public function retryAfter(): int
    {
        return RateLimiter::availableIn($this->key());
    }

    private function key(): string
    {
        return "{$this->name}:codes";
    }

    private function max(): int
    {
        return Config::integer($this->setting);
    }
}

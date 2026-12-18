<?php

namespace App\Domain\Notebook\Reminders;

use App\Domain\Actions\Rejection;
use App\Support\Time\LocalDate;
use App\Support\Time\LocalTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Opakování připomínky Zápisníku (#300): strukturované pravidlo, které předal model (četnost, krok, den v měsíci);
 * kód z věty nic nečte. Výskyty se počítají z místního kalendáře firmy: čas dne zůstává tentýž i přes změnu času
 * a den, který v měsíci není (31. v únoru, 29. února), padne na poslední den měsíce, přitom pravidlo si pamatuje
 * původní den, takže v dalším měsíci je zase 31. Jediné místo pravidla „kdy je další výskyt“.
 */
final readonly class Recurrence
{
    /** Četnost => [dní, měsíců] jednoho kroku; v kalendáři se počítá z dat, ne podle jména četnosti. */
    private const array STEPS = ['daily' => [1, 0], 'weekly' => [7, 0], 'monthly' => [0, 1], 'yearly' => [0, 12]];

    public const array UNITS = ['daily', 'weekly', 'monthly', 'yearly'];

    public const int MAX_EVERY = 100;

    /** Pojistka smyčky při hledání výskytu po dlouhém výpadku plánovače. */
    private const int MAX_STEPS = 20000;

    private function __construct(public string $unit, public int $every, public ?int $day, public string $time) {}

    /**
     * Pravidlo pro připomínku s prvním časem `$first`; den měsíce a čas dne se vezmou z prvního času v pásmu
     * firmy, den jde přepsat (každého 31., když první čas padl na 28. února).
     *
     * @throws Rejection
     */
    public static function start(string $unit, int $every, ?int $day, CarbonImmutable $first, Timezone $timezone): self
    {
        if (! in_array($unit, self::UNITS, true) || $every < 1 || $every > self::MAX_EVERY) {
            throw new Rejection('invalid_repeat', 'Opakování je daily, weekly, monthly, nebo yearly, s krokem 1 až '.self::MAX_EVERY.'.');
        }
        $local = $first->setTimezone($timezone->name);
        $monthly = self::STEPS[$unit][1] > 0;
        if ($day !== null && (! $monthly || $day < 1 || $day > 31)) {
            throw new Rejection('invalid_repeat_day', 'Den v měsíci (1 až 31) patří jen k měsíčnímu a ročnímu opakování.');
        }

        return new self($unit, $every, $monthly ? ($day ?? $local->day) : null, $local->format('H:i'));
    }

    /**
     * Pravidlo z uložených dat, nebo `null`, když data nedávají smysl (neznámá četnost, krok mimo meze, chybí čas dne);
     * volající pak nic neposílá a nehádá výchozí četnost.
     *
     * @param  array<mixed>  $stored
     */
    public static function fromArray(array $stored): ?self
    {
        $day = $stored['day'] ?? null;
        $unit = $stored['unit'] ?? null;
        $every = $stored['every'] ?? null;
        $time = $stored['time'] ?? null;
        if (! in_array($unit, self::UNITS, true) || ! is_int($every) || $every < 1 || $every > self::MAX_EVERY || ! is_string($time)) {
            return null;
        }

        return new self($unit, $every, is_int($day) ? $day : null, $time);
    }

    /** @return array{unit: string, every: int, day: int|null, time: string} */
    public function toArray(): array
    {
        return ['unit' => $this->unit, 'every' => $this->every, 'day' => $this->day, 'time' => $this->time];
    }

    /**
     * První výskyt po `$current` i po `$now`: zmeškané výskyty (plánovač stál) se slijí do jednoho upozornění.
     */
    public function after(CarbonImmutable $current, CarbonImmutable $now, Timezone $timezone): CarbonImmutable
    {
        $date = CarbonImmutable::parse($timezone->localDate($current)->__toString().' 00:00:00', 'UTC');
        $time = LocalTime::fromString($this->time);
        for ($step = 0; $step < self::MAX_STEPS; $step++) {
            $date = $this->advance($date);
            $next = $timezone->day(LocalDate::fromString($date->format('Y-m-d')))->occurrences($time)[0];
            if ($next > $current && $next > $now) {
                return $next;
            }
        }

        return $now->addDay();
    }

    private function advance(CarbonImmutable $date): CarbonImmutable
    {
        [$days, $months] = self::STEPS[$this->unit] ?? self::STEPS['daily'];
        if ($months === 0) {
            return $date->addDays($days * $this->every);
        }
        $month = $date->startOfMonth()->addMonthsNoOverflow($months * $this->every);

        return $month->setDate($month->year, $month->month, min($this->day ?? 1, $month->daysInMonth));
    }
}

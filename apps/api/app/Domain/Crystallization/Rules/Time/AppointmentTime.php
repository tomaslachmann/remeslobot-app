<?php

namespace App\Domain\Crystallization\Rules\Time;

use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotValue;
use App\Support\Time\LocalDate;
use App\Support\Time\LocalTime;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Den a případně čas ze strukturované hodnoty (`day`, `time`), jak je vrátil model: den s časem,
 * nebo jen den. Čte jen pole hodnoty, nikdy text přepisu.
 */
final readonly class AppointmentTime
{
    private function __construct(public LocalDate $day, public ?LocalTime $time) {}

    /** Nese hodnota den? Jiná hodnota pravidlům času nepatří. */
    public static function carries(SlotValue $value): bool
    {
        return is_string($value->data['day'] ?? null);
    }

    /** Den a čas hodnoty; `null`, když hodnota den nenese, nebo den či čas nejdou přečíst. */
    public static function of(SlotValue $value): ?self
    {
        $day = $value->data['day'] ?? null;
        $time = $value->data['time'] ?? null;

        if (! is_string($day) || ($time !== null && ! is_string($time))) {
            return null;
        }

        try {
            return new self(LocalDate::fromString($day), $time === null ? null : LocalTime::fromString($time));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Je dřív než `$other`? Dřívější den, nebo týž den s dřívějším časem; den bez času na tentýž
     * den dřív není (neví se, kdy).
     */
    public function isBefore(self $other): bool
    {
        $days = $this->day->compare($other->day);

        if ($days !== 0 || $this->time === null || $other->time === null) {
            return $days < 0;
        }

        return $this->time->secondsSinceMidnight() < $other->time->secondsSinceMidnight();
    }

    /** Tentýž den v čase `$seconds` od půlnoci. */
    public function at(int $seconds): self
    {
        return new self($this->day, LocalTime::fromString(self::value($seconds)));
    }

    /**
     * Už je pryč? Den bez času, když je před dnešním dnem firmy; den s časem po posledním výskytu
     * času (podzimní dvojí hodina) před časem okna.
     */
    public function isPast(ValueContext $context): bool
    {
        $last = $this->lastInstant($context);

        return $last === null
            ? $this->day->compare($context->timezone->localDate($context->now)) < 0
            : $last < $context->now;
    }

    /** Poslední okamžik, kdy čas v pásmu firmy nastane; `null` u dne bez času. */
    public function lastInstant(ValueContext $context): ?CarbonImmutable
    {
        return $this->time === null ? null : $context->timezone->day($this->day)->occurrences($this->time)[1];
    }

    /** Čas dne pro text člověku („3:00“, „15:30“). */
    public static function spoken(int $secondsSinceMidnight): string
    {
        return sprintf('%d:%02d', ...self::clock($secondsSinceMidnight));
    }

    /** Čas dne ve tvaru hodnoty (`HH:MM`). */
    public static function value(int $secondsSinceMidnight): string
    {
        return sprintf('%02d:%02d', ...self::clock($secondsSinceMidnight));
    }

    /** @return array{int, int} hodiny a minuty */
    private static function clock(int $secondsSinceMidnight): array
    {
        return [intdiv($secondsSinceMidnight, 3600), intdiv($secondsSinceMidnight % 3600, 60)];
    }
}

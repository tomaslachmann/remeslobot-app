<?php

namespace App\Domain\Crystallization\Rules\Time;

use App\Domain\Crystallization\Slots\SlotValue;
use App\Support\Time\LocalDate;
use App\Support\Time\LocalTime;
use InvalidArgumentException;

/**
 * Den a čas ze strukturované hodnoty času (`day`, `time`), jak je vrátil model. Čte jen pole
 * hodnoty, nikdy text přepisu.
 */
final readonly class AppointmentTime
{
    private function __construct(public LocalDate $day, public LocalTime $time) {}

    /** Nese hodnota den a čas? Jiná hodnota pravidlům času nepatří. */
    public static function carries(SlotValue $value): bool
    {
        return self::fields($value) !== null;
    }

    /** Den a čas hodnoty; `null`, když je hodnota nenese, nebo nejdou přečíst. */
    public static function of(SlotValue $value): ?self
    {
        $fields = self::fields($value);

        if ($fields === null) {
            return null;
        }

        try {
            return new self(LocalDate::fromString($fields[0]), LocalTime::fromString($fields[1]));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /** @return array{string, string}|null `day` a `time` hodnoty */
    private static function fields(SlotValue $value): ?array
    {
        $day = $value->data['day'] ?? null;
        $time = $value->data['time'] ?? null;

        return is_string($day) && is_string($time) ? [$day, $time] : null;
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

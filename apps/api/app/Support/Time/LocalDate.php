<?php

namespace App\Support\Time;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Stringable;

/**
 * Kalendářní den (Y-m-d), který v kalendáři existuje, bez časového pásma. Den
 * v týdnu plyne z kalendáře, ne z pásma: 2011-12-30 je pátek, i když v Pacific/Apia
 * ten den nenastal.
 */
final readonly class LocalDate implements Stringable
{
    private function __construct(
        public int $year,
        public int $month,
        public int $day,
    ) {}

    public static function fromString(string $date): self
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException("Neplatné datum {$date}, čekám Y-m-d.");
        }

        return new self((int) $parts[1], (int) $parts[2], (int) $parts[3]);
    }

    /**
     * ISO den v týdnu, 1 = pondělí.
     */
    public function dayOfWeek(): int
    {
        return (int) gmdate('N', $this->utcMidnight());
    }

    /**
     * Půlnoc tohoto dne zapsaná jako v UTC (Unix timestamp). V UTC má každý den
     * 86 400 s, takže k ní jde přičíst místní čas dne a dostat ho jako číslo.
     */
    public function utcMidnight(): int
    {
        return (new DateTimeImmutable((string) $this, new DateTimeZone('UTC')))->getTimestamp();
    }

    public function compare(self $other): int
    {
        return $this->utcMidnight() <=> $other->utcMidnight();
    }

    public function next(): self
    {
        return $this->plusDays(1);
    }

    public function previous(): self
    {
        return $this->plusDays(-1);
    }

    /** Den o `$days` kalendářních dní dál (záporné `$days` zpět); počítá se v UTC, kde má každý den 86 400 s. */
    public function plusDays(int $days): self
    {
        return self::fromString(gmdate('Y-m-d', $this->utcMidnight() + $days * 86400));
    }

    /** První den kalendářního měsíce, do kterého den patří (měsíc stropu útraty, #1118). */
    public function firstOfMonth(): self
    {
        return new self($this->year, $this->month, 1);
    }

    /** První den následujícího měsíce. */
    public function firstOfNextMonth(): self
    {
        return $this->firstOfMonth()->plusDays(31)->firstOfMonth();
    }

    public function __toString(): string
    {
        return sprintf('%04d-%02d-%02d', $this->year, $this->month, $this->day);
    }
}

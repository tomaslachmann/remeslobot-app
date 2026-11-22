<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\CollisionRetries;

use Carbon\CarbonImmutable;

/**
 * Pokus o kartu srážky (#352, část 4c): kolikátý odložený podnět po události srážky `appointment.requested` to je.
 * Pokusy `1…ATTEMPTS` budí myšlení znovu, poslední (`ATTEMPTS + 1`) už nebudí a jen řekne, že karta nevznikla.
 * Pokusy jdou po stejném odstupu ({@see self::dueTimes()}) a poslední vždy s rezervou před lhůtou podržení, ať se
 * podržení neuvolní tiše (upřesnění orchestrátora k 4c v review #1343).
 * Zapisuje se do `source_ref` podnětu jako `{event_id}:collision_retry:{attempt}`: tentýž pokus podruhé
 * nevznikne (UNIQUE `company_id`, `kind`, `source_ref`).
 */
final readonly class CollisionRetry
{
    /** Kolikrát se myšlení po události srážky probudí znovu, když karta srážky nevznikla. */
    public const int ATTEMPTS = 2;

    private const string MARK = 'collision_retry';

    private function __construct(public string $eventId, public int $attempt) {}

    public static function sourceRef(string $eventId, int $attempt): string
    {
        return $eventId.':'.self::MARK.':'.$attempt;
    }

    /** Pokus z `source_ref` podnětu; `null`, když podnět pokusem o kartu srážky není. */
    public static function of(string $sourceRef): ?self
    {
        $parts = explode(':', $sourceRef);

        return count($parts) === 3 && $parts[1] === self::MARK && ctype_digit($parts[2]) ? new self($parts[0], (int) $parts[2]) : null;
    }

    /**
     * Časy pokusů `1…ATTEMPTS + 1` od `$from`: po `$minutes`, ale poslední nejpozději `$reserveMinutes` před `$deadline`
     * (lhůta nejbližšího podržení srážky, které čeká na řemeslníka); když se pokusy nevejdou, rozloží se rovnoměrně do
     * zbylé doby, a když už žádná nezbývá, přijdou hned.
     *
     * @return list<CarbonImmutable>
     */
    public static function dueTimes(CarbonImmutable $from, int $minutes, ?CarbonImmutable $deadline, int $reserveMinutes): array
    {
        $count = self::ATTEMPTS + 1;
        $span = $minutes * 60 * $count;
        if ($deadline !== null) {
            $span = max(0, min($span, $deadline->subMinutes($reserveMinutes)->getTimestamp() - $from->getTimestamp()));
        }

        return array_map(fn (int $attempt) => $from->addSeconds(intdiv($span * $attempt, $count)), range(1, $count));
    }

    /** Poslední pokus myšlení nebudí: když karta pořád není, řemeslník dostane oznámení. */
    public function exhausted(): bool
    {
        return $this->attempt > self::ATTEMPTS;
    }
}

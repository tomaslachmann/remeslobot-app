<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\CollisionRetries;

use Carbon\CarbonImmutable;

/**
 * Pokus o kartu srážky (#352, část 4c): kolikátý odložený podnět po události srážky `appointment.requested` to je.
 * Pokusy `1…ATTEMPTS` budí myšlení znovu, závěrečná kontrola (`ATTEMPTS + 1`) už nebudí a jen ověří, že karta je.
 * Časy jsou v okně od události do lhůty podržení mínus rezerva ({@see self::dueTimes()}), ať se podržení neuvolní
 * tiše (upřesnění orchestrátora k 4c v review #1343).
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
     * Časy pokusů podle čísla pokusu, od `$from`. Okno sahá do `$deadline` mínus `$reserveMinutes` (lhůta nejbližšího
     * podržení srážky, které čeká na řemeslníka), bez lhůty na `ATTEMPTS + 1` odstupů po `$minutes`. Když se do okna
     * vejdou všechny pokusy aspoň po `$minMinutes`, jdou rovnoměrně po `$minutes`, nejvýš do konce okna. Jinak zbude
     * jen závěrečná kontrola v polovině okna, nejdřív za `$minMinutes`: nikdy není splatná v tahu, který budí sama
     * událost srážky, takže myšlení dostane aspoň jednu šanci kartu založit (review #1345, S1).
     *
     * @return array<int, CarbonImmutable> čas podle čísla pokusu
     */
    public static function dueTimes(CarbonImmutable $from, int $minutes, int $minMinutes, ?CarbonImmutable $deadline, int $reserveMinutes): array
    {
        $count = self::ATTEMPTS + 1;
        $window = $deadline === null ? $minutes * 60 * $count : $deadline->subMinutes($reserveMinutes)->getTimestamp() - $from->getTimestamp();
        if ($window < $minMinutes * 60 * $count) {
            return [$count => $from->addSeconds(max(intdiv($window, 2), $minMinutes * 60))];
        }
        $span = min($minutes * 60 * $count, $window);
        $times = [];
        foreach (range(1, $count) as $attempt) {
            $times[$attempt] = $from->addSeconds(intdiv($span * $attempt, $count));
        }

        return $times;
    }

    /** Závěrečná kontrola myšlení nebudí: když karta pořád není, řemeslník dostane oznámení. */
    public function exhausted(): bool
    {
        return $this->attempt > self::ATTEMPTS;
    }
}

<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\CollisionRetries;

use App\Domain\Company\Persona\TradesmanAddress;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Oznámení řemeslníkovi po závěrečné kontrole srážky bez karty (#352, část 4c): věta z kódu jen s fakty, bez návrhu
 * řešení a bez tvrzení, že návrh nevznikl (platí i před prvním tahem myšlení, review #1345, S1). V oslovení řemeslníka
 * (ty, vy) jako ostatní zprávy řemeslníkovi z kódu (L5).
 */
final readonly class CollisionNotice
{
    private const array WAITING = ['Dva čekající termíny se kryjí a čekají na tvoje rozhodnutí.', 'Dva čekající termíny se kryjí a čekají na vaše rozhodnutí.'];

    /** `%s` je lhůta do věty s předložkou („ve středu 11. listopadu ve 12:00“). */
    private const array DEADLINE = [' Když nerozhodneš, podržení se %s uvolní.', ' Když nerozhodnete, podržení se %s uvolní.'];

    /** Věta oznámení; `$deadline` je nejbližší lhůta podržení srážky, které čeká na řemeslníka. */
    public static function text(TradesmanAddress $address, ?CarbonImmutable $deadline, Timezone $timezone): string
    {
        return $address->pick(...self::WAITING)
            .($deadline === null ? '' : sprintf($address->pick(...self::DEADLINE), SpokenTime::on($deadline, $timezone)));
    }
}

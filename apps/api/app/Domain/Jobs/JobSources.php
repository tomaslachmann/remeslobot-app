<?php

namespace App\Domain\Jobs;

use App\Domain\Rooms\Channels\Channels;

/**
 * Zdroj poptávky (CONTEXT: Zdroj poptávky, `jobs.source_channel`): jméno kanálu první zprávy
 * zakázky z registru {@see Channels}, nebo {@see self::MANUAL}, když ji řemeslník zadal ručně
 * nebo řekl parťákovi sám. Je to jen informace o kanálu: kdo smí jaký počáteční stav,
 * rozhoduje aktér ({@see JobStatusPolicy::allowsInitial()}). Jediné místo seznamu: používá
 * ho akce i schéma události.
 */
final readonly class JobSources
{
    /** Zakázka nevznikla zprávou v kanálu, řemeslník ji zadal ručně. */
    public const string MANUAL = 'manual';

    public function __construct(private Channels $channels) {}

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return [...$this->channels->names(), self::MANUAL];
    }
}

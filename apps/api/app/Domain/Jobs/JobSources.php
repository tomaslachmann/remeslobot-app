<?php

namespace App\Domain\Jobs;

use App\Domain\Rooms\Channels\Channels;

/**
 * Zdroj zakázky (`jobs.source_channel`): jméno kanálu z registru {@see Channels}, když
 * zakázka vznikla ze strany zákazníka (příchozí zpráva, poptávka), nebo {@see self::MANUAL},
 * když ji založil uživatel (řemeslník nebo člen firmy) ručně nebo přes parťáka. Jediné
 * místo seznamu: používá ho akce i schéma události.
 */
final readonly class JobSources
{
    /** Zakázku založil uživatel, ne zákazník. */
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

<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues;

use App\Domain\Events\StoredEvent;

/**
 * Příprava složky před myslícím tahem (ADR 0044, #228): co se má zapsat dřív, než {@see CueTrigger} nad událostí
 * založí podnět a probudí tah, aby tah při čtení složky vždy našel, co z události plyne (třeba paměť o třikrát
 * zahozeném druhu návrhu). Běží ve stejné transakci konzumenta jako založení podnětu, pro každou událost, i takovou,
 * která podnět nezaloží; sama pozná, jestli se jí událost týká. Registrovaná pod
 * {@see WatcherServiceProvider::CUE_PREPARATIONS}.
 */
interface PreparesCue
{
    /** Čte a zapisuje ve firmě události (kontext konzumenta); opakování téže události nic nezdvojí. */
    public function prepare(StoredEvent $event): void;
}

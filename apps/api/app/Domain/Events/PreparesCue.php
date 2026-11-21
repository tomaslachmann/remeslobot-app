<?php

namespace App\Domain\Events;

/**
 * Příprava složky před myslícím tahem (ADR 0044, #228): co se má zapsat dřív, než spouštěč podnětů nad událostí
 * založí podnět a probudí tah, aby tah při čtení složky vždy našel, co z události plyne (třeba paměť o třikrát
 * zahozeném druhu návrhu). Běží ve stejné transakci konzumenta jako založení podnětu, pro každou událost, i takovou,
 * která podnět nezaloží; sama pozná, jestli se jí událost týká. Registrovaná pod
 * `WatcherServiceProvider::CUE_PREPARATIONS`.
 *
 * Výjimka z přípravy zastaví spouštěč podnětů nad firmou, dokud se událost nevyřeší, takže příprava má vracet
 * chybu, na kterou stačí `report()`, a vyhazovat jen to, co opravdu nesmí jít dál. Rozhraní je v `Events`, ne vedle
 * spouštěče podnětů: moduly mimo Hlídače (`Assistant/Rejections`) nesmějí odkazovat na třídy variant v `Modes`
 * (`NamedRegistryModulesTest`).
 */
interface PreparesCue
{
    /** Čte a zapisuje ve firmě události (kontext konzumenta); opakování téže události nic nezdvojí. */
    public function prepare(StoredEvent $event): void;
}

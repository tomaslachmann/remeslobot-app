<?php

namespace App\Domain\Events;

/**
 * Pojistka kódem za myšlení (review #1344 S1, #231): co se musí stát i tehdy, když podnět události nedošel
 * k vlastnímu myšlení, protože ho stráž zahodila (úsporný režim) nebo sloučila do porady (tvrdý strop útraty,
 * denní strop tahů). V běžném provozu rozhoduje myšlení a pojistka se nevolá. Sama pozná, jestli se jí událost
 * týká; jádro se podle druhu události nevětví. Registrovaná pod {@see EventsServiceProvider::SKIPPED_CUE_COVERS}.
 *
 * Rozhraní je v `Events` jako {@see PreparesCue}: moduly mimo Hlídače nesmějí odkazovat na třídy variant v `Modes`.
 */
interface CoversSkippedCue
{
    /**
     * Čte a zapisuje ve firmě události (kontext konzumenta), mimo transakci stráže. Opakování téže události
     * nic nezdvojí (klíč z ID události).
     */
    public function cover(StoredEvent $event): void;
}

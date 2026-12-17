<?php

namespace App\Domain\Drawer\Records;

/**
 * Značka druhu záznamu, jehož záznamy nesou částky, i když se nesčítá (platby, dobropisy). Bára je může zopakovat,
 * proto tah, který takový záznam přečetl, jde přes kontrolu částek stejně jako po čtení druhu s mírou
 * ({@see RecordKinds::carriesMoney()}, #850, review #2092 S1). Druh s mírou peníze nese vždy, značku nepotřebuje.
 */
interface CarriesMoney {}

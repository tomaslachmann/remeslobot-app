<?php

namespace App\Domain\Events;

/**
 * Typ události, který stav záznamu, jak ho ukazuje šuplík a jak ho nástroj vrátil, nemění (#1717, review S1): technická
 * nebo oznamovací stopa, třeba vyrenderované PDF, první otevření v portálu nebo připomínka karty. Snímek záznamu
 * v paměti nástrojů se kvůli ní nezastará (`SnapshotVersions`). Značku nese sám
 * typ, jádro paměti se podle druhu nevětví. Bez značky se událost počítá jako změna: chybějící značka dá nanejvýš
 * značku navíc, ne zastaralý snímek bez ní. Rozhodnutí o každém typu drží `tests/Arch/EventRecordEffectsTest.php` (#2384).
 */
interface LeavesRecordUnchanged {}

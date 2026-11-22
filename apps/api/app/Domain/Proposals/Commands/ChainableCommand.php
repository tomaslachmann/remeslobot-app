<?php

namespace App\Domain\Proposals\Commands;

/**
 * Odložený příkaz, který se sám hlásí jako krok příkazu v řetězu (`chain`, #352, review #1319 S1). Řetěz přijme
 * jen takový krok (fail-closed): schopnosti, kterými schválení skládá text karty, nabízí „Ráno v …“ nebo dává
 * fakta pro myšlení, se ptá jen příkazu z horní úrovně, takže krok s nimi by je v řetězu ztratil. Které
 * schopnosti krok mít smí, říká řetěz sám.
 */
interface ChainableCommand extends DeferredCommand {}

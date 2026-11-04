<?php

namespace App\Domain\Conversation\Changes;

use App\Domain\Conversation\Things\Things;
use App\Support\Time\LocalDate;

/**
 * Co se v rozhovoru změnilo (vize 5.1, zakladatel 4. 11. 2026 v #220): kolik věcí přibylo
 * ({@see Things}) a kolik otevřených návrhů firmy na řemeslníka čeká, i těch starších.
 *
 * Od Minule: `seenSeq` je poslední záznam, který řemeslník viděl na obrazovce, `seenOn` den firmy,
 * kdy ho viděl. Bez Minule (`seenSeq` a `seenOn` jsou `null`) jsou to věci dneška od začátku dne;
 * `started` je `false` jen při úplném startu: v rozhovoru řemeslníka není žádná věc a ve firmě
 * nečeká žádný otevřený návrh. Zprávy řemeslníka start nemění; otevřený návrh firmy ano, i když
 * na něj rozhovor neodkazuje (nový člen firmy s čekajícím návrhem úplný start nemá).
 */
final readonly class ChangesSince
{
    public function __construct(
        public ?LocalDate $seenOn,
        public ?int $seenSeq,
        public int $things,
        public int $waiting,
        public bool $started = true,
    ) {}
}

<?php

namespace App\Domain\Events;

/**
 * Typ události, nad kterou se má parťák zamyslet (CONTEXT: Podnět, ADR 0044). Kód jen pozná, že se
 * stalo něco k zamyšlení; jestli se ozvat, rozhodne parťák v myslícím tahu. Typ sám říká, ke komu
 * se událost váže, takže sběr podnětů se podle druhu události nevětví. Technické přechody vrátí
 * `null`.
 */
interface Cueing extends EventType
{
    /**
     * Subjekt podnětu, nebo `null`, když k zamyšlení nic není. Čte ve firmě z `CompanyContext::run()`
     * konzumenta; záznam, na který událost odkazuje, už nemusí existovat, to je `null`, ne výjimka.
     */
    public function cueSubject(StoredEvent $event): ?CueSubject;
}

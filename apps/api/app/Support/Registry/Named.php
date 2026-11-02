<?php

namespace App\Support\Registry;

/**
 * Varianta v registru ({@see NamedRegistry}): stálé jméno, pod kterým se ukládá a hledá.
 */
interface Named
{
    /**
     * Stálé jméno varianty v datech (`^[a-z][a-z_]{0,31}$`, hlídá ho i CHECK sloupce); nemění
     * se. Jméno už uložené v datech registr najít musí, takže odebrat modul (nebo ho
     * přejmenovat) jde jen s datovou migrací jeho řádků.
     */
    public function name(): string;
}

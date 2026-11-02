<?php

namespace App\Support\Registry;

/**
 * Varianta v registru ({@see NamedRegistry}): stálé jméno, pod kterým se ukládá a hledá.
 */
interface Named
{
    /** Tvar jména (POSIX i PCRE): hlídá ho {@see NamedRegistry} i CHECK sloupců, kde se jméno ukládá. */
    public const string PATTERN = '^[a-z][a-z_]{0,31}$';

    /**
     * Stálé jméno varianty v datech ({@see self::PATTERN}); nemění
     * se. Jméno už uložené v datech registr najít musí, takže odebrat modul (nebo ho
     * přejmenovat) jde jen s datovou migrací jeho řádků.
     */
    public function name(): string;
}

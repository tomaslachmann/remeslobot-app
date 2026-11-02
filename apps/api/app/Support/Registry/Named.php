<?php

namespace App\Support\Registry;

/**
 * Varianta v registru ({@see NamedRegistry}): stálé jméno, pod kterým se ukládá a hledá.
 */
interface Named
{
    /** Stálé jméno varianty v datech; nemění se. */
    public function name(): string;
}

<?php

namespace App\Domain\Assistant\ClaimChecks;

/**
 * Co vrátila kontrola textu ({@see ClaimCheck::verdict()}): nálezy a odpovědi na otázky, které jí volající položil navíc.
 */
final readonly class CheckVerdict
{
    /**
     * @param  list<string>  $findings  co v textu nemá oporu; prázdné = text smí dál
     * @param  array<string, bool>  $answers  odpověď na každou položenou otázku podle jejího jména; co kontrola neřekla, je `false`
     * @param  list<string>  $quotes  citace míst s nálezem, jak je kontrola z textu opsala; nález bez citace tu chybí
     */
    public function __construct(public array $findings, public array $answers = [], public array $quotes = []) {}
}

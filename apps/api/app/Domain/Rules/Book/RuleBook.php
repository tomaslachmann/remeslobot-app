<?php

namespace App\Domain\Rules\Book;

use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\ScopeTypes;

/**
 * Čtecí model oddílu Dohody v Šuplíku (#262): všechny dohody firmy, které teď platí ({@see RulesInEffect::everything()}),
 * od nejnovější. Vynucené (kód je drží) a volné (věty, kterými se Bára řídí) rozliší modul druhu, popisek rozsahu
 * modul rozsahu. Ukončené a nahrazené verze v něm nejsou. Čte ve firmě z kontextu (RLS).
 *
 * Aplikaci ho podává přihrádka Dohody (`Drawer\Sections\Agreements`, #295).
 * Stejné řádky s ID verze dostane Bára v nástroji `end_rule` (#1616): dohoda se ukončuje jen přes ni, vypínač v Šuplíku není.
 */
final readonly class RuleBook
{
    public function __construct(private RulesInEffect $rules, private RuleKinds $kinds, private ScopeTypes $scopes) {}

    /** @return list<RuleBookEntry> */
    public function entries(): array
    {
        $entries = [];
        foreach ($this->rules->everything() as $rule) {
            // Kniha ukazuje jen dohody; výchozí věta bez dohody rozsah (a tedy popisek) nemá.
            $label = $rule->scopeLabel($this->scopes);
            if ($label !== null) {
                $entries[] = new RuleBookEntry($rule, $this->kinds->get($rule->kind)->enforced(), $label);
            }
        }

        return $entries;
    }

    /** Kolik dohod firmy teď platí (údaj na dlaždici přihrádky); popisky rozsahů kvůli počtu nečte. */
    public function count(): int
    {
        return count($this->rules->everything());
    }
}

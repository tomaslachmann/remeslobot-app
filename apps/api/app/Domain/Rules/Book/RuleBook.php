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
 * TODO(#295): oddíl Dohody v Šuplíku (API v kontraktu a obrazovka) ho ukáže; vypínač je ukončení verze, které
 * zavře její `valid_during`. „Čeká na tvoje ano“ jsou čekající návrhy dohod (`agree_rule`, #261, z porady #193).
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
}

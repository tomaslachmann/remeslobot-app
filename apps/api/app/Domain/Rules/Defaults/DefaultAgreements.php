<?php

namespace App\Domain\Rules\Defaults;

use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\ProvidesDefaults;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleOrigin;

/**
 * Výchozí dohody nové firmy (ADR 0044, dodatek 5. 12. 2026; #1791). Zakladatel: „vse je dohoda my jen dodame
 * defaulty“. Výchozí stav Báry je proto dohoda, kterou firma vidí v Šuplíku a přes Báru změní nebo zruší, ne konstanta
 * v kódu. Které to jsou, říkají druhy samy ({@see ProvidesDefaults}); jádro jen sestaví zápis s původem `default`.
 * Zapisuje je registrace s firmou (`SignIn`). Co přibude, stávající firmy nedostanou samo:
 * doplní jim to migrace (volitelná činnost, #2538), jinak platí stav bez dohody.
 */
final readonly class DefaultAgreements
{
    public function __construct(private RuleKinds $kinds) {}

    /** @return list<AgreeRule> */
    public function forNewCompany(): array
    {
        $agreements = [];
        foreach ($this->kinds->all() as $kind) {
            foreach ($kind instanceof ProvidesDefaults ? $kind->defaults() : [] as $default) {
                $agreements[] = new AgreeRule($kind->name(), $default['scope_type'], null, '', RuleOrigin::Default->value, $default['params']);
            }
        }

        return $agreements;
    }
}

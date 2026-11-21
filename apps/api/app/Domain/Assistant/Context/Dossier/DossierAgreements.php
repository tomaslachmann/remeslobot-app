<?php

namespace App\Domain\Assistant\Context\Dossier;

use App\Domain\Assistant\Context\ToneBrief;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleSource;
use App\Domain\Rules\RuleTarget;
use Carbon\CarbonImmutable;

/**
 * Dohody s řemeslníkem, které pro subjekt platí (ADR 0044, Dohody): věty, kterými se Bára řídí. Nejsou
 * to data o subjektu, proto stojí mimo datovou část složky, citované se zdrojem stejnou cestou jako
 * tón ({@see ToneBrief}, {@see RuleSource::cite()}): „dohoda řemeslníka“ a pokyn, co z ní plyne.
 * Volných dohod platí víc najednou a jsou tu všechny ({@see RulesInEffect::all()}, #261), u ostatních
 * druhů jen ta nejkonkrétnější. Výchozí věty druhů bez dohody tu nejsou. Čte ve firmě
 * z `CompanyContext::run()` volajícího.
 */
final readonly class DossierAgreements
{
    private const string HEADING = 'Dohody s řemeslníkem, které tu platí (řiď se jimi):';

    /** Pokyn za dohodou: věta je řemeslníkova, Bára z ní potřebuje vědět, co má dělat sama (review #449). */
    private const string FOLLOW = 'Řiď se tím, jak to řemeslník chce.';

    public function __construct(private RulesInEffect $rules, private RuleKinds $kinds) {}

    /** Blok dohod pro `$target` k okamžiku `$at`; `null`, když žádná dohoda neplatí. */
    public function of(RuleTarget $target, CarbonImmutable $at): ?string
    {
        $agreements = array_filter(
            array_merge(...array_map(fn (RuleKind $kind) => $this->rules->all($kind->name(), $target, $at), $this->kinds->all())),
            fn (RuleInEffect $rule) => $rule->source === RuleSource::Agreement,
        );
        if ($agreements === []) {
            return null;
        }

        return implode("\n", [self::HEADING, ...array_map(
            fn (RuleInEffect $rule) => '- ('.$rule->source->label().', rozsah '.$rule->scopeType.'): '.$rule->source->cite($rule->sentence, self::FOLLOW),
            array_values($agreements),
        )]);
    }
}

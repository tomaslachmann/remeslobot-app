<?php

namespace App\Domain\Rules;

use App\Domain\Rules\Actions\AgreeRule;

/** Povolení z karty ({@see AreaGrants::agreement()}): dohoda, kterou by zápis dal, a co by po něm platilo. */
final readonly class ProposedGrant
{
    /**
     * @param  RulesInEffect  $then  dohody, jak by platily po zápisu ({@see RulesInEffect::assuming()})
     * @param  list<string>  $ended  věty dohod, které zápis ukončí (užší oblast na stejném rozsahu domluvená jinak)
     */
    public function __construct(public AgreeRule $rule, public RulesInEffect $then, public array $ended) {}
}

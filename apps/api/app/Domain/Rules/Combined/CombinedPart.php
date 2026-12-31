<?php

namespace App\Domain\Rules\Combined;

use App\Domain\Rules\Actions\AgreeRule;

/** Jedna dohoda karty s víc dohodami ({@see CombinedAgreements}): co se zapíše a co k ní karta řekne. */
final readonly class CombinedPart
{
    /**
     * @param  AgreeRule  $rule  dohoda i s tím, kterou nahradí (`supersedes`) a které ukončí (`ends`)
     * @param  string  $says  věta karty
     * @param  string|null  $for  pro koho platí, když ne pro celou firmu
     * @param  string|null  $replaces  věta dohody, kterou nahradí
     * @param  list<string>  $endsSentences  věty odporujících dohod, které ukončí
     * @param  bool  $holds  už platí, takže se nezapíše
     * @param  string|null  $basis  platná dohoda, díky které už platí, nebo se kterou se kříží
     * @param  bool  $crosses  kříží se s platnou dohodou, takže na tuhle kartu nepatří
     */
    public function __construct(
        public AgreeRule $rule,
        public string $says,
        public ?string $for,
        public ?string $replaces,
        public array $endsSentences,
        public bool $holds,
        public ?string $basis,
        public bool $crosses,
    ) {}
}

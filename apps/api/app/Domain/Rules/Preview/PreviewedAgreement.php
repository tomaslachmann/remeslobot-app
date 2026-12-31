<?php

namespace App\Domain\Rules\Preview;

use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\RuleInEffect;

/** Jedna dohoda v náhledu karty ({@see AgreementPreview}): co se zapíše a co to udělá s dohodami, které už platí. */
final readonly class PreviewedAgreement
{
    /**
     * @param  AgreeRule  $rule  dohoda, jak se zapíše
     * @param  string  $sentence  kanonická věta
     * @param  string  $says  co karta řekne: kanonická věta, nebo co se bude po potvrzení dít
     * @param  string  $for  pro koho platí
     * @param  bool  $forEveryone  platí pro celou firmu
     * @param  RuleInEffect|null  $replaced  dohoda, kterou nahradí
     * @param  list<RuleInEffect>  $replaceable  dohody na stejném rozsahu, které by nová mohla nahradit, a návrh neřekl, jestli některou nahrazuje; od novější
     * @param  list<RuleInEffect>  $ended  odporující dohody, které zápis ukončí; od starší
     * @param  RuleInEffect|null  $same  stejná dohoda, která už platí
     * @param  bool  $chosen  řemeslník ji na kartě nechal vybranou
     * @param  bool  $holds  vybraná, ale nic by nezměnila, takže se nezapíše
     * @param  string|null  $caveat  co karta u dohody přiznává
     */
    public function __construct(
        public AgreeRule $rule,
        public RuleKind $kind,
        public string $sentence,
        public string $says,
        public string $for,
        public bool $forEveryone,
        public ?RuleInEffect $replaced,
        public array $replaceable,
        public array $ended,
        public ?RuleInEffect $same,
        public bool $chosen,
        public bool $holds,
        public ?string $caveat,
    ) {}

    public function isWritten(): bool
    {
        return $this->chosen && ! $this->holds;
    }
}

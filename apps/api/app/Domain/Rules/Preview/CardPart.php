<?php

namespace App\Domain\Rules\Preview;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Internal\RuleDraft;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** Dohoda karty vedle platných dohod téhož druhu na stejném rozsahu: která z nich s ní nemůže platit dál. */
final readonly class CardPart
{
    /**
     * @param  string  $versionId  pod kterým ID se zapíše
     * @param  RuleInEffect|null  $replaced  dohoda, kterou nahradí
     * @param  list<RuleInEffect>  $replaceable  jako {@see PreviewedAgreement::$replaceable}
     * @param  RuleInEffect|null  $same  stejná dohoda, která už platí
     * @param  list<RuleInEffect>  $contradicted  dohody, kterým odporuje; od starší
     */
    private function __construct(
        public AgreeRule $rule,
        public RuleDraft $draft,
        public string $versionId,
        public ?RuleInEffect $replaced,
        public array $replaceable,
        public ?RuleInEffect $same,
        public array $contradicted,
    ) {}

    /**
     * U druhu, jehož dohoda platí na rozsahu jen jedna, pozná nahrazovanou kód. U volných vět to musí říct model
     * (`supersedes`), jinak platí vedle sebe.
     *
     * @throws Rejection dohodu by nešlo zapsat
     * @throws ModelNotFoundException člověk nebo zakázka rozsahu z jiné firmy
     */
    public static function of(AgreeRule $rule, RulesInEffect $rules, string $companyId, string $versionId): self
    {
        $draft = RuleDraft::from($rule, $companyId);
        $onScope = $rules->onScope($draft->kind->name(), $draft->scopeType, $draft->scopeId);
        $related = fn (AgreementRelation $relation): array => array_values(array_filter($onScope, fn (RuleInEffect $other): bool => AgreementRelation::between($draft->kind, $draft->params, $other->params) === $relation));
        $replaces = $related(AgreementRelation::Replaces);
        $same = array_find($replaces, fn (RuleInEffect $other): bool => $other->params == $draft->params && ($draft->params !== [] || $other->sentence === $draft->sentence));
        $replaced = $draft->kind->stacks() ? null : $replaces[0] ?? null;
        if ($rule->supersedes !== null) {
            $replaced = array_find($onScope, fn (RuleInEffect $other): bool => $other->versionId === strtolower($rule->supersedes))
                ?? throw new Rejection('rule_version_not_current', 'Nahradit jde jen dohodu, která na stejném rozsahu platí a je stejného druhu.');
            AgreementRelation::requireReplaces($draft->kind, $draft->params, $replaced->params);
        }

        return new self($rule, $draft, $versionId, $replaced, $rule->supersedes === null ? $replaces : [], $same, array_reverse($related(AgreementRelation::Contradicts)));
    }

    /**
     * Dohody, které zápis ukončí. O dohodě, kterou nahrazuje jiná vybraná část karty, tahle nerozhoduje: „ve všem se ptej,
     * ale termíny dál sama“.
     *
     * @param  list<self>  $chosen
     * @return list<RuleInEffect>
     */
    public function ended(array $chosen): array
    {
        return array_values(array_filter($this->contradicted, fn (RuleInEffect $other): bool => ! array_any($chosen, fn (self $part): bool => $part->replaced?->versionId === $other->versionId)));
    }

    /**
     * Dvě části, ze kterých může platit jen jedna, karta nenabídne: co platí, řekne řemeslník.
     *
     * @throws Rejection `rule_parts_contradict`
     */
    public function requireBeside(self $other): void
    {
        if ($this->draft->kind->name() === $other->draft->kind->name() && $this->draft->scopeType === $other->draft->scopeType && $this->draft->scopeId === $other->draft->scopeId
            && ($this->draft->kind->stacks() ? $this->draft->sentence === $other->draft->sentence : AgreementRelation::between($this->draft->kind, $this->draft->params, $other->draft->params) === AgreementRelation::Replaces)) {
            throw new Rejection('rule_parts_contradict', "dohody „{$other->draft->sentence}“ a „{$this->draft->sentence}“ mluví o tomtéž a platit může jen jedna. Když z jeho slov není jasné která, zeptej se ho, a pošli jen tu.");
        }
    }
}

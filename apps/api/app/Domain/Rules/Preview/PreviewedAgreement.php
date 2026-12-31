<?php

namespace App\Domain\Rules\Preview;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Internal\RuleDraft;
use App\Domain\Rules\Internal\RuleRecords;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\NotesOnCard;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\ScopeTypes;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** Jedna dohoda v náhledu ({@see AgreementPreview}): co se zapíše a co to udělá s dohodami, které už platí. */
final readonly class PreviewedAgreement
{
    /**
     * @param  string  $sentence  kanonická věta
     * @param  string  $for  pro koho platí
     * @param  RuleInEffect|null  $replaced  dohoda, kterou nahradí (`supersedes`)
     * @param  list<RuleInEffect>  $replaceable  dohody, vedle kterých platit nemůže, a vstup žádnou nahradit neřekl; od novější
     * @param  list<RuleInEffect>  $ended  odporující dohody, které zápis ukončí; od starší
     * @param  RuleInEffect|null  $same  stejná dohoda, která už platí; jestli nová přesto něco změní, řekne `Crossings::changesNothing()`
     * @param  string|null  $note  na co karta upozorní
     */
    private function __construct(
        public AgreeRule $rule,
        public RuleKind $kind,
        public string $sentence,
        public string $for,
        public ?RuleInEffect $replaced,
        public array $replaceable,
        public array $ended,
        public ?RuleInEffect $same,
        public ?string $note,
    ) {}

    /**
     * Nahradit jde jen platnou dohodu téhož druhu na stejném rozsahu, kterou nová nahradit musí
     * ({@see AgreementRelation::Replaces}); zápis to pod zámkem ověří znovu ({@see RuleRecords}).
     *
     * @throws Rejection
     * @throws ModelNotFoundException
     */
    public static function of(AgreeRule $rule, RulesInEffect $rules, string $companyId): self
    {
        $draft = RuleDraft::from($rule, $companyId);
        $scope = app(ScopeTypes::class)->get($draft->scopeType);
        $onScope = $rules->onScope($draft->kind->name(), $draft->scopeType, $draft->scopeId);
        $replaces = array_values(array_filter($onScope, fn (RuleInEffect $other): bool => AgreementRelation::between($draft->kind, $draft->params, $other->params) === AgreementRelation::Replaces));
        $replaced = null;
        if ($rule->supersedes !== null) {
            $replaced = array_find($onScope, fn (RuleInEffect $other): bool => $other->versionId === strtolower($rule->supersedes))
                ?? throw new Rejection('rule_version_not_current', 'Nahradit jde jen dohodu, která na stejném rozsahu platí a je stejného druhu.');
            AgreementRelation::requireReplaces($draft->kind, $draft->params, $replaced->params);
        }
        // Co zápisem skončí a nahradit se nemá, to odporuje.
        $known = array_map(fn (RuleInEffect $other): ?string => $other->versionId, $replaces);
        $ended = array_values(array_filter(array_reverse($rules->assuming($rule)->displaced()), fn (RuleInEffect $other): bool => ! in_array($other->versionId, $known, true)));
        $replaceable = $replaced === null ? $replaces : [];
        $same = array_find($replaceable, fn (RuleInEffect $other): bool => $other->params == $draft->params && ($draft->params !== [] || $other->sentence === $draft->sentence));

        return new self(
            $rule,
            $draft->kind,
            $draft->sentence,
            $scope->label($draft->scopeId),
            $replaced,
            $replaceable,
            $ended,
            // Kdo něco nahrazuje nebo ukončí, něco mění vždy (review #1783 S1).
            $ended === [] ? $same : null,
            $draft->kind instanceof NotesOnCard ? $draft->kind->cardNote($draft->params, $scope) : $draft->caveat(),
        );
    }
}

<?php

namespace App\Domain\Rules\Preview;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Internal\RuleDraft;
use App\Domain\Rules\Internal\RuleRecords;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\ChangesNothing;
use App\Domain\Rules\Kinds\NotesOnCard;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\ScopeType;
use App\Domain\Rules\Scopes\ScopeTypes;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/** Jedna dohoda v náhledu ({@see AgreementPreview}): co se zapíše a co to udělá s dohodami, které už platí. */
final readonly class PreviewedAgreement
{
    /**
     * @param  array<string, mixed>  $params  v uloženém tvaru
     * @param  string  $sentence  kanonická věta
     * @param  string  $for  pro koho platí
     * @param  RuleInEffect|null  $replaced  dohoda, kterou nahradí (`supersedes`)
     * @param  list<RuleInEffect>  $replaceable  dohody, vedle kterých platit nemůže, a vstup žádnou nahradit neřekl; od novější
     * @param  list<RuleInEffect>  $ended  odporující dohody, které zápis ukončí; od starší
     * @param  RuleInEffect|null  $same  stejná dohoda, která už platí
     * @param  string|null  $unchanged  proč nic nezmění, i když stejná neplatí ({@see ChangesNothing}); část věty pro Báru
     * @param  string|null  $note  na co karta upozorní
     */
    private function __construct(
        public RuleKind $kind,
        public ScopeType $scope,
        public array $params,
        public string $sentence,
        public string $for,
        public ?RuleInEffect $replaced,
        public array $replaceable,
        public array $ended,
        public ?RuleInEffect $same,
        public ?string $unchanged,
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
        $replaced = null;
        if ($rule->supersedes !== null) {
            $replaced = array_find($onScope, fn (RuleInEffect $other): bool => $other->versionId === strtolower($rule->supersedes))
                ?? throw new Rejection('rule_version_not_current', 'Nahradit jde jen dohodu, která na stejném rozsahu platí a je stejného druhu.');
            AgreementRelation::requireReplaces($draft->kind, $draft->params, $replaced->params);
        }
        $replaceable = $replaced === null ? AgreementRelation::Replaces->among($draft->kind, $draft->params, $onScope) : [];
        $ended = array_reverse(AgreementRelation::Contradicts->among($draft->kind, $draft->params, $onScope));
        $same = array_find($replaceable, fn (RuleInEffect $other): bool => $other->params == $draft->params && ($draft->params !== [] || $other->sentence === $draft->sentence));

        return new self(
            $draft->kind,
            $scope,
            $draft->params,
            $draft->sentence,
            $scope->label($draft->scopeId),
            $replaced,
            $replaceable,
            $ended,
            // Kdo něco nahrazuje nebo ukončí, něco mění vždy (review #1783 S1).
            $ended === [] ? $same : null,
            $same === null && $replaced === null && $ended === [] && $draft->kind instanceof ChangesNothing
                ? $draft->kind->unchanged($draft->params, $scope->specificity(), $rules->withSpecificity($draft->kind->name()))
                : null,
            $draft->kind instanceof NotesOnCard ? $draft->kind->cardNote($draft->params, $scope) : $draft->caveat(),
        );
    }
}

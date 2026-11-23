<?php

namespace App\Domain\Rules\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Rules\Internal\RuleDraft;
use App\Domain\Rules\Internal\RuleRecords;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\ComposesSentence;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\ScopeTypes;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Řemeslník potvrdí dohodu (CONTEXT: Dohoda; ADR 0044, #259): vznikne nová dohoda s první
 * verzí, nebo nová verze, která nahradí verzi `supersedes` téhož druhu na stejné úrovni rozsahu. Nahrazená
 * verze se ukončí (`valid_during`), nesmaže. Dohody vznikají jen od řemeslníka, který je
 * potvrdil (`confirmed_by`); parťák za něj dohodu jen navrhne (třída rizika „vždy na
 * potvrzení“, změna vlastních pravidel parťáka).
 *
 * Když na stejné úrovni rozsahu už platí vynucená dohoda téhož druhu, akce ji nepřepíše:
 * odmítne `rule_conflict` s `conflicting_rule_version_id`, tedy nabídkou nahrazení; s tímto ID
 * v `supersedes` ji nahradí. Odporující volné věty posoudí model a nahrazení navrhne sám (#261).
 *
 * Dohoda pro člověka nebo zakázku se týká jejího zákazníka ({@see ConcernsCustomer}, #261): zákazníka
 * říká typ rozsahu z načteného agregátu. Firma, role a skupina žádného jednoho zákazníka nemají.
 * Parťák ji navrhuje nástrojem `propose_rule` a po souhlasu ji provede odložený příkaz `agree_rule`.
 */
final readonly class AgreeRule implements Action, AlwaysConfirm, ConcernsCustomer
{
    /**
     * @param  string  $canonicalSentence  věta, kterou řemeslník potvrdil; druh, který ji skládá sám z parametrů
     *                                     ({@see ComposesSentence}), ji nečte
     * @param  array<mixed>  $params  parametry druhu (ověří modul druhu)
     */
    public function __construct(
        public string $kind,
        public string $scopeType,
        public ?string $scopeId,
        public string $canonicalSentence,
        public string $origin,
        public array $params = [],
        public ?string $originRef = null,
        public ?string $supersedes = null,
    ) {}

    /** Neznámý typ rozsahu žádného zákazníka nemá; odmítne ho až {@see handle()}. */
    public function customerId(): ?string
    {
        return app(ScopeTypes::class)->find($this->scopeType)?->customerId($this->scopeId);
    }

    /**
     * Co řemeslník potvrdí, dřív než se dohoda zapíše (karta návrhu, #261): ověří druh, rozsah,
     * parametry a větu stejně jako zápis a vrátí kanonickou větu, pro koho dohoda platí (jméno
     * z databáze) a větu dohody, kterou nahrazuje. Nahradit jde jen platnou dohodu firmy téhož
     * druhu na stejné úrovni rozsahu, která s novou souvisí ({@see AgreementRelation}); zápis to ověří znovu ({@see RuleRecords::supersede()}).
     * Ve firmě z kontextu.
     *
     * @return array{sentence: string, scope: string, replaces: ?string}
     *
     * @throws Rejection
     * @throws ModelNotFoundException člověk nebo zakázka rozsahu z jiné firmy
     */
    public function describe(string $companyId): array
    {
        $draft = RuleDraft::from($this, $companyId);
        $replaced = null;
        if ($this->supersedes !== null) {
            $sameScope = app(RulesInEffect::class)->onScope($draft->kind->name(), $draft->scopeType, $draft->scopeId);
            $replaced = array_find($sameScope, fn (RuleInEffect $rule) => $rule->versionId === strtolower((string) $this->supersedes))
                ?? throw new Rejection('rule_version_not_current', 'Nahradit jde jen dohodu, která na stejném rozsahu platí a je stejného druhu.');
            AgreementRelation::requireRelated($draft->kind, $draft->params, $replaced->params);
        }

        return [
            'sentence' => $draft->sentence,
            'scope' => app(ScopeTypes::class)->get($draft->scopeType)->label($draft->scopeId),
            'replaces' => $replaced?->sentence,
        ];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::Tradesman || $context->actor->id === null) {
            throw new Rejection('tradesman_only', 'Dohodu potvrzuje jen řemeslník.');
        }
        $draft = RuleDraft::from($this, $context->companyId());

        return $this->supersedes === null
            ? RuleRecords::agree($context, $draft)
            : RuleRecords::supersede($context, $draft, $this->supersedes);
    }
}

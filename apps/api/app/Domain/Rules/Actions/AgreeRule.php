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
 * v `supersedes` ji nahradí. Odporující volné věty posoudí model (#261).
 *
 * Dohoda pro člověka nebo zakázku se týká jejího zákazníka ({@see ConcernsCustomer}, #261): zákazníka
 * říká typ rozsahu z načteného agregátu. Firma, role a skupina žádného jednoho zákazníka nemají.
 * Parťák ji navrhuje nástrojem `propose_rule` a po souhlasu ji provede odložený příkaz `agree_rule`.
 */
final readonly class AgreeRule implements Action, AlwaysConfirm, ConcernsCustomer
{
    /**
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
     * parametry a větu stejně jako zápis a vrátí kanonickou větu a pro koho dohoda platí (jméno
     * z databáze). Ve firmě z kontextu.
     *
     * @return array{sentence: string, scope: string}
     *
     * @throws Rejection
     * @throws ModelNotFoundException člověk nebo zakázka rozsahu z jiné firmy
     */
    public function describe(string $companyId): array
    {
        $draft = RuleDraft::from($this, $companyId);

        return ['sentence' => $draft->sentence, 'scope' => app(ScopeTypes::class)->get($draft->scopeType)->label($draft->scopeId)];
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

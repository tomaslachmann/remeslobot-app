<?php

namespace App\Domain\Rules\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Rules\Internal\RuleDraft;
use App\Domain\Rules\Internal\RuleRecords;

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
 * Značka {@see ConcernsNoCustomer} jako u ostatních nastavení firmy (okno zpráv). TODO(#261):
 * nástroj parťáka nad dohodou pro jednoho člověka ji přepne na `ConcernsCustomer`.
 */
final readonly class AgreeRule implements Action, AlwaysConfirm, ConcernsNoCustomer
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

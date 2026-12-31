<?php

namespace App\Domain\Rules\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Rules\Internal\RuleDraft;
use App\Domain\Rules\Internal\RuleLocks;
use App\Domain\Rules\Internal\RuleRecords;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\Templates\RuleTemplate;
use App\Domain\Rules\Templates\RuleTemplates;
use App\Support\Database\TransactionLock;

/**
 * Řemeslník jedním „ano“ potvrdí výchozí dohody svého oboru (#262, ADR 0044; zakladatel 21. 11. 2026: šablona se
 * potvrzuje celá, jednotlivé dohody jde pak vypnout nebo upravit v Šuplíku). Z každé šablony oboru
 * ({@see RuleTemplates}) vznikne dohoda firmy s původem `template` a odkazem na šablonu (`origin_ref`), stejnou cestou
 * jako každá jiná dohoda ({@see RuleRecords::agree()}). Šablona, ze které firma už dohodu má, druhou nezaloží, takže
 * opakované potvrzení nic nezdvojí; potvrzení téže firmy a oboru jdou za sebou (zámek), aby to platilo i při souběhu; dohod je víc,
 * proto napřed {@see RuleLocks::all()}.
 * Platí to i pro dohodu, kterou řemeslník mezitím ukončil ({@see EndRule}) nebo nahradil: zakladatel 5. 12. 2026
 * „muze to uziovatel zakazat“, a #1616 „šablonu po ukončení znovu nenabízet“.
 * Potvrzuje jen řemeslník; změna pravidel parťáka je vždy na potvrzení.
 *
 * Při seznámení šablony ukáže karta `adopt_rule_templates` (#305), kterou založí Bára nástrojem
 * `propose_rule_templates`; obor firmy (`companies.trade`, volný text) klíči šablony (`flooring`) přiřadí ona, kód ho
 * nečte (ADR 0041).
 */
final readonly class AdoptRuleTemplates implements Action, AlwaysConfirm, ConcernsNoCustomer
{
    /** `$trade` je obor, jehož šablonu řemeslník potvrdil (klíč šablony, např. `flooring`). */
    public function __construct(public string $trade) {}

    /**
     * @return array{rule_version_ids: list<string>}
     *
     * @throws Rejection `tradesman_only`, `rule_template_not_found`
     */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::Tradesman || $context->actor->id === null) {
            throw new Rejection('tradesman_only', 'Dohodu potvrzuje jen řemeslník.');
        }
        TransactionLock::acquire('rule_templates_adopt', $context->companyId().':'.$this->trade);
        $added = [];
        $templates = app(RuleTemplates::class)->notAdopted($this->trade);
        RuleLocks::all($context, array_map(fn (RuleTemplate $template): RuleKind => app(RuleKinds::class)->get($template->kind), $templates));
        foreach ($templates as $template) {
            $agree = new AgreeRule($template->kind, $template->scopeType, null, $template->sentence, RuleOrigin::Template->value, $template->params, originRef: $template->id);
            $added[] = RuleRecords::agree($context, RuleDraft::from($agree, $context->companyId()))['rule_version_id'];
        }

        return ['rule_version_ids' => $added];
    }
}

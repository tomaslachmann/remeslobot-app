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
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Templates\RuleTemplates;
use App\Support\Database\TransactionLock;

/**
 * Řemeslník jedním „ano“ potvrdí výchozí dohody svého oboru (#262, ADR 0044; zakladatel 21. 11. 2026: šablona se
 * potvrzuje celá, jednotlivé dohody jde pak vypnout nebo upravit v Šuplíku). Z každé šablony oboru
 * ({@see RuleTemplates}) vznikne dohoda firmy s původem `template` a odkazem na šablonu (`origin_ref`), stejnou cestou
 * jako každá jiná dohoda ({@see RuleRecords::agree()}). Šablona, ze které už platí dohoda, druhou nezaloží, takže
 * opakované potvrzení nic nezdvojí; potvrzení téže firmy a oboru jdou za sebou (zámek), aby to platilo i při souběhu.
 * Potvrzuje jen řemeslník; změna pravidel parťáka je vždy na potvrzení.
 *
 * TODO(#305): seznámení ukáže šablony oboru firmy a potvrzení předá sem; obor firmy (`companies.trade`, volný text)
 * klíči šablony (`flooring`) přiřadí seznámení, kód ho nečte.
 * TODO(#295): druhé potvrzení šablony po úpravě nebo vypnutí dohody ji přidá znovu; Šuplík rozhodne, jestli šablonu
 * nabízet znovu.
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
        $templates = app(RuleTemplates::class)->ofTrade($this->trade);
        if ($templates === []) {
            throw new Rejection('rule_template_not_found', 'Pro tenhle obor výchozí dohody nemám.');
        }
        $inEffect = $this->templatesInEffect();
        $adopted = [];
        foreach ($templates as $template) {
            if (in_array($template->id, $inEffect, true)) {
                continue;
            }
            $agree = new AgreeRule($template->kind, $template->scopeType, null, $template->sentence, RuleOrigin::Template->value, $template->params, originRef: $template->id);
            $adopted[] = RuleRecords::agree($context, RuleDraft::from($agree, $context->companyId()))['rule_version_id'];
        }

        return ['rule_version_ids' => $adopted];
    }

    /**
     * Šablony, ze kterých ve firmě z kontextu teď platí dohoda; ukončená nebo nahrazená verze nepočítá.
     *
     * @return list<string>
     */
    private function templatesInEffect(): array
    {
        $fromTemplate = array_filter(app(RulesInEffect::class)->everything(), fn (RuleInEffect $rule) => $rule->origin === RuleOrigin::Template);

        return array_values(array_filter(array_map(fn (RuleInEffect $rule) => $rule->originRef, $fromTemplate)));
    }
}

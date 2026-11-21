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
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\Templates\RuleTemplate;
use App\Domain\Rules\Templates\RuleTemplates;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Řemeslník jedním „ano“ potvrdí výchozí dohody svého oboru (#262, ADR 0044; zakladatel 21. 11. 2026: šablona se
 * potvrzuje celá, jednotlivé dohody jde pak vypnout nebo upravit v Šuplíku). Z každé šablony oboru
 * ({@see RuleTemplates}) vznikne dohoda firmy s původem `template` a odkazem na šablonu (`origin_ref`), stejnou cestou
 * jako každá jiná dohoda ({@see RuleRecords::agree()}). Šablona, ze které už platí dohoda, druhou nezaloží, takže
 * opakované potvrzení nic nezdvojí. Potvrzuje jen řemeslník; změna pravidel parťáka je vždy na potvrzení.
 *
 * TODO(#305): seznámení ukáže šablony oboru firmy a potvrzení předá sem; obor firmy (`companies.trade`, volný text)
 * klíči šablony (`flooring`) přiřadí seznámení, kód ho nečte.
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
        $templates = app(RuleTemplates::class)->ofTrade($this->trade);
        if ($templates === []) {
            throw new Rejection('rule_template_not_found', 'Pro tenhle obor výchozí dohody nemám.');
        }
        $adopted = [];
        foreach ($templates as $template) {
            if ($this->inEffect($template)) {
                continue;
            }
            $agree = new AgreeRule($template->kind, $template->scopeType, null, $template->sentence, RuleOrigin::Template->value, $template->params, originRef: $template->id);
            $adopted[] = RuleRecords::agree($context, RuleDraft::from($agree, $context->companyId()))['rule_version_id'];
        }

        return ['rule_version_ids' => $adopted];
    }

    /** Platí ve firmě z kontextu dohoda z této šablony? Ukončená nebo nahrazená nepočítá. */
    private function inEffect(RuleTemplate $template): bool
    {
        return DB::table('rule_versions as v')
            ->join('rules as r', fn (JoinClause $join) => $join->on('r.company_id', '=', 'v.company_id')->on('r.id', '=', 'v.rule_id'))
            ->where('v.origin', RuleOrigin::Template->value)
            ->where('v.origin_ref', $template->id)
            ->where('r.state', RuleState::Active->value)
            ->whereRaw('v.valid_during @> ?::timestamptz', [CarbonImmutable::now()->toIso8601ZuluString('microsecond')])
            ->exists();
    }
}

<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Internal\RuleLocks;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;

/**
 * Dohoda, která je pro celou firmu jedna a má vlastní cestu zápisu (okno zpráv, připomínky o víkendu): platnou dohodu druhu
 * nahradí, stejné parametry nic nezmění. Větu složí druh ({@see ComposesSentence}), zapisuje {@see AgreeRule}.
 */
final readonly class CompanyAgreement
{
    public function __construct(private RulesInEffect $rules, private RuleKinds $kinds) {}

    /**
     * Platnou dohodu čte až pod zámkem druhu ({@see LocksBeforeAgreement}), který si zápis bere tak jako tak: souběžně
     * nahrazenou dohodu tak nahradí znovu a neodmítne se.
     *
     * @param  array<string, mixed>  $params  parametry v uloženém tvaru druhu
     * @return array{rule_id: string, rule_version_id: string}
     *
     * @throws Rejection
     */
    public function agree(ActionContext $context, string $kind, array $params, RuleOrigin $origin): array
    {
        RuleLocks::kind($context, $this->kinds->get($kind));
        $current = $this->rules->onScope($kind, CompanyScopeType::NAME, $context->companyId())[0] ?? null;
        if ($current?->ruleId !== null && $current->versionId !== null && $current->params === $params) {
            return ['rule_id' => $current->ruleId, 'rule_version_id' => $current->versionId];
        }
        /** @var array{rule_id: string, rule_version_id: string, version: int} $agreed výsledek `RuleRecords` */
        $agreed = new AgreeRule($kind, CompanyScopeType::NAME, null, '', $origin->value, $params, supersedes: $current?->versionId)->handle($context);

        return ['rule_id' => $agreed['rule_id'], 'rule_version_id' => $agreed['rule_version_id']];
    }
}

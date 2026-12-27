<?php

namespace App\Domain\Rules\Kinds\CustomerReplies;

use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\ActPeople;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Judgement;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;

/**
 * Co o úkonu říká dohoda o odpovědích zákazníkům ({@see CustomerRepliesKind}, #1446): Bářinu odpověď zákazníkovi chce
 * řemeslník nejdřív vidět. Jiných úkonů se netýká. Pro každého z lidí úkonu rozhodne nejkonkrétnější dohoda, která na
 * něj platí, a stačí, když to chce u jednoho z nich: příjemce (kontaktní osoby), nebo zákazníka. Bez člověka rozhodne
 * dohoda pro celou firmu. Když odpověď odchází rovnou, druh o úkonu neříká nic.
 */
final readonly class CustomerRepliesJudge implements Judge
{
    public function __construct(private RulesInEffect $rules) {}

    public function judge(Act $act): ?Judgement
    {
        if (! $act->repliesToCustomer()) {
            return null;
        }
        foreach (ActPeople::of($act) as $person) {
            $rule = $this->rules->of(CustomerRepliesKind::NAME, RuleTarget::forCustomer($person));
            if ($rule !== null && CustomerRepliesKind::showsFirst($rule->params)) {
                return new Judgement(new Reason(Execution::RequireApproval, $rule, $person?->id));
            }
        }

        return null;
    }
}

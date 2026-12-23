<?php

namespace App\Domain\Rules\Kinds\CustomerReplies;

use App\Domain\People\Person;
use App\Domain\Rules\ReplyAgreements;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;

/** Odpovědi zákazníkům podle dohod {@see CustomerRepliesKind}: rozhodne nejkonkrétnější, která na zákazníka platí. */
final readonly class CustomerRepliesRules implements ReplyAgreements
{
    public function __construct(private RulesInEffect $rules) {}

    public function shownFirst(?Person $customer): ?RuleInEffect
    {
        $rule = $this->rules->of(CustomerRepliesKind::NAME, RuleTarget::forCustomer($customer));

        return $rule !== null && CustomerRepliesKind::showsFirst($rule->params) ? $rule : null;
    }
}

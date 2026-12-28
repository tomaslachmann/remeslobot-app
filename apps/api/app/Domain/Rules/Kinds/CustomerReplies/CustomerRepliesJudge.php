<?php

namespace App\Domain\Rules\Kinds\CustomerReplies;

use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\Authorization\Ruling;

/**
 * Co o úkonu říká dohoda o odpovědích zákazníkům ({@see CustomerRepliesKind}, #1446): Bářinu odpověď zákazníkovi chce
 * řemeslník nejdřív vidět, nebo smí odejít rovnou. Jiných úkonů se netýká. Pro každý cíl úkonu rozhodne nejkonkrétnější
 * dohoda, která pro něj platí; bez dohody druh neříká nic.
 */
final readonly class CustomerRepliesJudge implements Judge
{
    public function judge(Ruling $ruling): array
    {
        if (! $ruling->act->repliesToCustomer()) {
            return [];
        }
        $reasons = [];
        foreach ($ruling->targets as $target) {
            $rule = $ruling->rules(CustomerRepliesKind::NAME, $target)[0] ?? null;
            if ($rule !== null) {
                $reasons[] = new Reason(CustomerRepliesKind::showsFirst($rule->params) ? Execution::RequireApproval : Execution::Allow, $rule, $target);
            }
        }

        return $reasons;
    }
}

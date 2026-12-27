<?php

namespace App\Domain\Rules\Kinds\Autonomy;

use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Judgement;
use App\Domain\Rules\Authorization\Reason;

/**
 * Co o úkonu říká dohoda o samostatnosti ({@see AutonomyKind}, #1446): smí ho Bára provést sama, nebo se má zeptat.
 * Mluví jen o úkonu s oblastí; která dohoda rozhoduje, říká {@see AutonomyRules::governingFor()}. Úkon s podpisem
 * povolí jen dohoda, kterou řemeslník podepsal (#1617); nepodepsaná o něm neříká nic.
 *
 * Úroveň „sama“ navíc ztiší oznámení o zprávě zákazníkovi, kterou Bára zahájila sama (vlastní text #2023, šablona
 * #56). Úkon z brány oznamuje vždy.
 */
final readonly class AutonomyJudge implements Judge
{
    public function __construct(private AutonomyRules $rules) {}

    public function judge(Act $act): ?Judgement
    {
        $rule = $act->area === null ? null : $this->rules->governingFor($act->customerId, $act->area, $act->topic);
        if ($rule === null || ($act->needsSignedAgreement && ! $rule->signed)) {
            return null;
        }
        $level = AutonomyKind::levelOf($rule->params);

        return new Judgement(
            new Reason(AutonomyKind::grants($level) ? Execution::Allow : Execution::RequireApproval, $rule, $act->customerId),
            $level === AutonomyKind::ALONE && $act->initiatesMessage() ? Inform::Log : null,
        );
    }
}

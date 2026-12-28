<?php

namespace App\Domain\Rules\Kinds\Autonomy;

use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\Authorization\Ruling;
use App\Domain\Rules\Authorization\Topic;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;

/**
 * Co o úkonu říká dohoda o samostatnosti ({@see AutonomyKind}, #1446): smí ho Bára provést sama, nebo se má zeptat.
 * Mluví jen o úkonu s oblastí; pro každý cíl úkonu hlasuje každá dohoda, která mluví o jeho oblasti nebo tématu
 * ({@see AreaAgreements::speaksOf()}). Úkon s podpisem povolí jen dohoda, kterou řemeslník podepsal (#1617):
 * nepodepsané povolení o něm neříká nic, „zeptej se“ platí i nepodepsané.
 * O tom, jestli o úkonu dá vědět, nemluví: to říká dohoda o komunikaci (`NotifyJudge`).
 */
final readonly class AutonomyJudge implements Judge
{
    public function __construct(private MessageAreas $areas) {}

    public function judge(Ruling $ruling): array
    {
        $act = $ruling->act;
        if ($act->area === null) {
            return [];
        }
        $topics = array_map(fn (Topic $topic): string => $topic->name, $act->topics);
        $reasons = [];
        foreach ($ruling->targets as $target) {
            foreach ($ruling->rules(AutonomyKind::NAME, $target) as $rule) {
                $allows = AutonomyKind::grants(AutonomyKind::levelOf($rule->params));
                if (AreaAgreements::speaksOf($rule, $act->area, $topics, $this->areas) && ! ($allows && $act->requiresSignedAgreement && ! $rule->signed)) {
                    $reasons[] = new Reason($allows ? Execution::Allow : Execution::RequireApproval, $rule, $target);
                }
            }
        }

        return $reasons;
    }
}

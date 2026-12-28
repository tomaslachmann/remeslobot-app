<?php

namespace App\Domain\Rules\Kinds\Autonomy;

use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\Authorization\Ruling;
use App\Domain\Rules\Authorization\Topic;
use App\Domain\Rules\RuleInEffect;

/**
 * Co o úkonu říká dohoda o samostatnosti ({@see AutonomyKind}, #1446): smí ho Bára provést sama, nebo se má zeptat.
 * Mluví jen o úkonu s oblastí; pro každý cíl úkonu rozhodne dohoda podle {@see AutonomyRules::governing()}, u zprávy
 * s víc tématy přísnější z nich. Úkon s podpisem povolí jen dohoda, kterou řemeslník podepsal (#1617): nepodepsané
 * povolení o něm neříká nic, „zeptej se“ platí i nepodepsané.
 * O tom, jestli o úkonu dá vědět, nemluví: to říká dohoda o komunikaci (`NotifyJudge`).
 */
final readonly class AutonomyJudge implements Judge
{
    public function __construct(private AutonomyRules $rules) {}

    public function judge(Ruling $ruling): array
    {
        $act = $ruling->act;
        if ($act->area === null) {
            return [];
        }
        $reasons = [];
        foreach ($ruling->targets as $target) {
            $layers = $ruling->rules(AutonomyKind::NAME, $target);
            $governing = array_values(array_filter(array_map(
                fn (?string $topic): ?RuleInEffect => $this->rules->governing($layers, $act->area, $topic),
                $act->topics === [] ? [null] : array_map(fn (Topic $topic): string => $topic->name, $act->topics),
            )));
            $rule = array_find($governing, fn (RuleInEffect $rule): bool => ! self::allows($rule)) ?? ($governing[0] ?? null);
            if ($rule !== null && ! (self::allows($rule) && $act->requiresSignedAgreement && ! $rule->signed)) {
                $reasons[] = new Reason(self::allows($rule) ? Execution::Allow : Execution::RequireApproval, $rule, $target);
            }
        }

        return $reasons;
    }

    private static function allows(RuleInEffect $rule): bool
    {
        return AutonomyKind::grants(AutonomyKind::levelOf($rule->params));
    }
}

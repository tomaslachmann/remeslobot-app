<?php

namespace App\Domain\Rules\Kinds\Notify;

use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Judgement;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;

/**
 * Co o úkonu říká dohoda o komunikaci ({@see NotifyKind}, ADR 0051): jak se o něm řemeslník dozví. O provedení
 * nemluví. Mluví jen o úkonu s oblastí a vybírá se jako samostatnost ({@see AreaAgreements::governing()}):
 * konkrétnější rozsah, užší oblast; kde se oblasti kříží, platí hlasitější. Zúžená dohoda (`initiated_only`) se počítá
 * jen u zprávy zákazníkovi, kterou Bára zahájila sama.
 */
final readonly class NotifyJudge implements Judge
{
    public function __construct(private RulesInEffect $rules, private MessageAreas $areas) {}

    public function judge(Act $act): ?Judgement
    {
        if ($act->area === null) {
            return null;
        }
        $customer = $act->customerId === null ? null : Person::query()->with('roles')->find(PersonMerge::currentId($act->customerId));
        $layers = array_values(array_filter(
            $this->rules->layered(NotifyKind::NAME, RuleTarget::forCustomer($customer)),
            fn (RuleInEffect $rule): bool => $act->initiatesMessage() || ! NotifyKind::initiatedOnly($rule->params),
        ));
        $rule = AreaAgreements::governing($layers, $act->area, $act->topic, $this->areas, self::louder(...));

        return $rule === null ? null : new Judgement(new Reason(null, $rule, $act->customerId), NotifyKind::modeOf($rule->params));
    }

    /** Dohoda s hlasitější hodnotou; při shodě `$rule`. */
    private static function louder(RuleInEffect $rule, RuleInEffect $other): RuleInEffect
    {
        return NotifyKind::modeOf($other->params)->louderThan(NotifyKind::modeOf($rule->params)) ? $other : $rule;
    }
}

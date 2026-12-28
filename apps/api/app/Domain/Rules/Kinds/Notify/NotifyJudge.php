<?php

namespace App\Domain\Rules\Kinds\Notify;

use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Judgement;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\GrantTarget;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;

/**
 * Co o úkonu říká dohoda o komunikaci ({@see NotifyKind}, ADR 0051): jak se o něm řemeslník dozví. O provedení
 * nemluví. Mluví jen o úkonu s oblastí a vybírá se jako samostatnost ({@see AreaAgreements::governing()}):
 * konkrétnější rozsah, užší oblast; kde se oblasti kříží, platí hlasitější. Platí pro téhož člověka jako samostatnost
 * ({@see GrantTarget}): u zákazníka „mluvím jen já“ a u člověka mimo firmu se řemeslník o úkonu dozví jako bez dohody.
 *
 * Zúžená dohoda (`initiated_only`) se počítá jen u zprávy zákazníkovi, kterou Bára zahájila sama. Nese, co říkala úroveň
 * „sama“ (ADR 0051, Převod `alone`), a ta úkon s podpisem ztišila, jen když ji řemeslník podepsal (#1617): nepodepsaná
 * zúžená dohoda proto o úkonu s podpisem neříká nic a karta, kterou se Bára ptá, neztichne (etapa 4, #2539).
 */
final readonly class NotifyJudge implements Judge
{
    public function __construct(private RulesInEffect $rules, private MessageAreas $areas) {}

    public function judge(Act $act): ?Judgement
    {
        $target = $act->customerId === null ? new RuleTarget : GrantTarget::forCustomer($act->customerId);
        if ($act->area === null || $target === null) {
            return null;
        }
        $layers = array_values(array_filter(
            $this->rules->layered(NotifyKind::NAME, $target),
            fn (RuleInEffect $rule): bool => $act->initiatesMessage() || ! NotifyKind::initiatedOnly($rule->params),
        ));
        $rule = AreaAgreements::governing($layers, $act->area, $act->topic, $this->areas, self::louder(...));
        if ($rule === null || ($act->needsSignedAgreement && ! $rule->signed && NotifyKind::initiatedOnly($rule->params))) {
            return null;
        }

        return new Judgement(new Reason(null, $rule, $act->customerId), NotifyKind::modeOf($rule->params));
    }

    /** Dohoda s hlasitější hodnotou; při shodě `$rule`. */
    private static function louder(RuleInEffect $rule, RuleInEffect $other): RuleInEffect
    {
        return NotifyKind::modeOf($other->params)->louderThan(NotifyKind::modeOf($rule->params)) ? $other : $rule;
    }
}

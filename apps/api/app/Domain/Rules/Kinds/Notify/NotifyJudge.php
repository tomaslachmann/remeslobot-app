<?php

namespace App\Domain\Rules\Kinds\Notify;

use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\Authorization\Ruling;
use App\Domain\Rules\Authorization\Topic;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\RuleInEffect;

/**
 * Co o úkonu říká dohoda o komunikaci ({@see NotifyKind}, ADR 0051): jak se o něm řemeslník dozví. O provedení
 * nemluví. Mluví jen o úkonu s oblastí a pro každý cíl úkonu se vybírá jako samostatnost
 * ({@see AreaAgreements::governing()}): konkrétnější rozsah, užší oblast; kde se oblasti kříží, platí hlasitější.
 *
 * Zúžená dohoda (`initiated_only`) se počítá jen u zprávy, kterou Bára zahájila sama. Nese, co říkala úroveň „sama“
 * (ADR 0051, Převod `alone`), a ta úkon s podpisem ztišila, jen když ji řemeslník podepsal (#1617): nepodepsaná
 * zúžená dohoda proto o úkonu s podpisem neříká nic a karta, kterou se Bára ptá, neztichne (etapa 4, #2539).
 */
final readonly class NotifyJudge implements Judge
{
    public function __construct(private MessageAreas $areas) {}

    public function judge(Ruling $ruling): array
    {
        $act = $ruling->act;
        if ($act->area === null) {
            return [];
        }
        $reasons = [];
        foreach ($ruling->targets as $target) {
            $layers = array_values(array_filter(
                $ruling->rules(NotifyKind::NAME, $target),
                fn (RuleInEffect $rule): bool => $act->initiatesMessage() || ! NotifyKind::initiatedOnly($rule->params),
            ));
            $governing = array_values(array_filter(array_map(
                fn (?string $topic): ?RuleInEffect => AreaAgreements::governing($layers, $act->area, $topic, $this->areas, self::louder(...)),
                $act->topics === [] ? [null] : array_map(fn (Topic $topic): string => $topic->name, $act->topics),
            )));
            $rule = array_reduce($governing, fn (?RuleInEffect $loudest, RuleInEffect $rule): RuleInEffect => $loudest === null ? $rule : self::louder($loudest, $rule));
            if ($rule !== null && ! ($act->requiresSignedAgreement && ! $rule->signed && NotifyKind::initiatedOnly($rule->params))) {
                $reasons[] = new Reason(null, $rule, $target, NotifyKind::modeOf($rule->params));
            }
        }

        return $reasons;
    }

    /** Dohoda s hlasitější hodnotou; při shodě `$rule`. */
    private static function louder(RuleInEffect $rule, RuleInEffect $other): RuleInEffect
    {
        return NotifyKind::modeOf($other->params)->louderThan(NotifyKind::modeOf($rule->params)) ? $other : $rule;
    }
}

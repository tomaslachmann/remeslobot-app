<?php

namespace App\Domain\Rules\Kinds\Notify;

use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\Authorization\Ruling;
use App\Domain\Rules\Authorization\Topic;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;

/**
 * Co o úkonu říká dohoda o komunikaci ({@see NotifyKind}, ADR 0051): jak se o něm řemeslník dozví. O provedení
 * nemluví. Mluví jen o úkonu s oblastí; pro každý cíl úkonu hlasuje každá dohoda, která mluví o jeho oblasti nebo
 * tématu ({@see AreaAgreements::speaksOf()}).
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
        $topics = array_map(fn (Topic $topic): string => $topic->name, $act->topics);
        $reasons = [];
        foreach ($ruling->targets as $target) {
            foreach ($ruling->rules(NotifyKind::NAME, $target) as $rule) {
                $narrowed = NotifyKind::initiatedOnly($rule->params);
                if (AreaAgreements::speaksOf($rule, $act->area, $topics, $this->areas) && ! ($narrowed && (! $act->initiatesMessage() || ($act->requiresSignedAgreement && ! $rule->signed)))) {
                    $reasons[] = new Reason(null, $rule, $target, NotifyKind::modeOf($rule->params));
                }
            }
        }

        return $reasons;
    }
}

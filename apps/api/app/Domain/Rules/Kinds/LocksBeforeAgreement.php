<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Actions\ActionContext;
use App\Domain\Rules\Internal\RuleRecords;

/**
 * Druh, jehož dohodu čte kód pod vlastním zámkem (review #1302 S1): před zápisem nové verze si zámek vezme sám, na
 * každé cestě zápisu ({@see RuleRecords}, tedy i `AgreeRule` a `AdoptRuleTemplates`). Zámek se bere před řádkem
 * a zámkem rozsahu té dohody, ať pořadí zámků sedí s pořadím čtenářů druhu. `AdoptRuleTemplates` před ním drží
 * `rule_templates_adopt` a zámky rozsahu dřívějších šablon; cyklus z toho nevznikne, protože držitel zámku druhu
 * si zámky dohod jiných druhů nebere.
 */
interface LocksBeforeAgreement extends RuleKind
{
    public function lockBeforeAgreement(ActionContext $context): void;
}

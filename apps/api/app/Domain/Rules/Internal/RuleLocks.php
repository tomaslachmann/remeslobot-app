<?php

namespace App\Domain\Rules\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Rules\Kinds\LocksBeforeAgreement;
use App\Domain\Rules\Kinds\RuleKind;
use App\Support\Database\TransactionLock;

/**
 * Zámky zápisů dohod ({@see RuleRecords}) v pořadí, které musí dodržet každý zápis: nejdřív zámek druhu, jehož dohodu
 * kód čte pod vlastním zámkem ({@see LocksBeforeAgreement}), pak zámek rozsahu, teprve potom čas zápisu a zámky řádků.
 */
final class RuleLocks
{
    public static function kind(ActionContext $context, RuleKind $kind): void
    {
        if ($kind instanceof LocksBeforeAgreement) {
            $kind->lockBeforeAgreement($context);
        }
    }

    public static function scope(ActionContext $context, string $kind, string $scopeType, string $scopeId): void
    {
        TransactionLock::acquire('rule_scope', implode(':', [$context->companyId(), $kind, $scopeType, $scopeId]));
    }
}

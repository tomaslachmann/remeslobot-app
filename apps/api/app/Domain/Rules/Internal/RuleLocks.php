<?php

namespace App\Domain\Rules\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Rules\Kinds\LocksBeforeAgreement;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleVersion;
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

    /**
     * Zámky dvou dohod, které se zapíšou v jedné transakci: vždy ve stejném pořadí, ať na sebe dva souběžné zápisy
     * nečekají navzájem. Zápis si je pak vezme znovu, to už nečeká.
     */
    public static function both(ActionContext $context, RuleDraft $one, RuleVersion $other): void
    {
        $kinds = [$one->kind->name() => $one->kind, $other->kind => app(RuleKinds::class)->get($other->kind)];
        ksort($kinds);
        foreach ($kinds as $kind) {
            self::kind($context, $kind);
        }
        $scopes = [[$one->kind->name(), $one->scopeType, $one->scopeId], [$other->kind, $other->scope_type, $other->scope_id]];
        sort($scopes);
        foreach ($scopes as $scope) {
            self::scope($context, ...$scope);
        }
    }

    public static function scope(ActionContext $context, string $kind, string $scopeType, string $scopeId): void
    {
        TransactionLock::acquire('rule_scope', implode(':', [$context->companyId(), $kind, $scopeType, $scopeId]));
    }
}

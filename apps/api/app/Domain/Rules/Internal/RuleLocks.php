<?php

namespace App\Domain\Rules\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Rules\Kinds\LocksBeforeAgreement;
use App\Domain\Rules\Kinds\RuleKind;
use App\Support\Database\TransactionLock;

/**
 * Zámky zápisů dohod ({@see RuleRecords}) v pořadí, které musí dodržet každý zápis: nejdřív zámek druhu, jehož dohodu
 * kód čte pod vlastním zámkem ({@see LocksBeforeAgreement}), pak zámek rozsahu, teprve potom čas zápisu a zámky řádků.
 * Zápis víc dohod z jedné karty ({@see self::all()}) nesmí běžet vedle žádného jiného, proto ostatní berou se zámkem
 * rozsahu i sdílený zámek dohod firmy.
 */
final class RuleLocks
{
    private const string COMPANY = 'rules';

    public static function kind(ActionContext $context, RuleKind $kind): void
    {
        if ($kind instanceof LocksBeforeAgreement) {
            $kind->lockBeforeAgreement($context);
        }
    }

    public static function scope(ActionContext $context, string $kind, string $scopeType, string $scopeId): void
    {
        TransactionLock::acquireShared(self::COMPANY, $context->companyId());
        TransactionLock::acquire('rule_scope', implode(':', [$context->companyId(), $kind, $scopeType, $scopeId]));
    }

    /**
     * Zámky zápisu víc dohod najednou: druhy všech a pak dohody celé firmy, takže co se pod nimi přečte, platí až do konce
     * transakce, i u dohody, kterou zápis nemění.
     *
     * @param  list<RuleKind>  $kinds
     */
    public static function all(ActionContext $context, array $kinds): void
    {
        usort($kinds, fn (RuleKind $a, RuleKind $b): int => $a->name() <=> $b->name());
        foreach ($kinds as $kind) {
            self::kind($context, $kind);
        }
        TransactionLock::acquire(self::COMPANY, $context->companyId());
    }
}

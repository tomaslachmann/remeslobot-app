<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\UserAction;
use App\Domain\Users\Deletion\AccountDeletion;
use App\Domain\Users\Deletion\AccountDeletionChanged;
use Illuminate\Support\Facades\DB;

/**
 * Obnovení účtu v ochranné lhůtě (#323): žádost o smazání se zruší a všechno zůstane, jak bylo. Podpis nechce, uživatel
 * se právě přihlásil a nic se neztrácí. Zařízení zůstanou odhlášená. Účet, který ke smazání není (obnovený kartou v jiné
 * firmě), nic nemění a výsledek je `restored: false`.
 */
final readonly class RestoreAccount implements UserAction
{
    /** Lhůta skončila, účet se maže. */
    public const string TOO_LATE = 'account_restore_too_late';

    /** @throws Rejection {@see self::TOO_LATE} */
    public function handle(ActionContext $context): array
    {
        $deletion = AccountDeletion::own();
        if ($deletion?->restorable() === false) {
            throw self::tooLate();
        }
        $userId = (string) $context->actor->id;
        $restored = DB::table('account_deletions')->where('user_id', $userId)->delete() === 1;
        if ($restored) {
            event(new AccountDeletionChanged($userId));
        }

        return ['restored' => $restored];
    }

    public static function tooLate(): Rejection
    {
        return new Rejection(self::TOO_LATE, 'Účet už obnovit nejde, lhůta skončila.');
    }
}

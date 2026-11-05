<?php

namespace App\Domain\Conversation\Changes\Prepared;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\UserContext;
use LogicException;

/**
 * Řádek věty o změnách pro rozhovor uživatele pod zámkem (#461), společný akcím, které ho mění:
 * zapisuje jen systém (příprava na pozadí) v `UserContext` vlastníka rozhovoru a souběžné zápisy
 * téhož rozhovoru čekají na sebe.
 */
final class LockedSentence
{
    private const string LOCK_SCOPE = 'conversation_change_sentence';

    /**
     * Uložený řádek, nebo nový neuložený pro `$userId`.
     *
     * @throws Rejection
     */
    public static function of(ActionContext $context, string $userId): PreparedSentence
    {
        $userId = strtolower($userId);
        if (UserContext::current() !== $userId) {
            throw new LogicException('Věta o změnách se zapisuje jen v UserContext vlastníka rozhovoru (RLS company_user_owner).');
        }
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('not_system', 'Větu o změnách připravuje jen systém.');
        }
        TransactionLock::acquire(self::LOCK_SCOPE, strtolower($context->companyId()).":{$userId}");

        return PreparedSentence::query()->where('user_id', $userId)->first() ?? new PreparedSentence(['user_id' => $userId]);
    }
}

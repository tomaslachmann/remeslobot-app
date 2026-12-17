<?php

namespace App\Domain\AccessGrants\Actions;

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;

/**
 * Uživatel přístup odebere (#77): vypínačem v Účtu, nebo parťák za něj kartou (#1634; změna přístupů parťáka
 * je vždy na potvrzení, CONTEXT: Třída rizika). Stav
 * `revoked` a modul druhu smaže data, která parťák přístupem dostal. Data se smažou vždy (mohla přijít
 * i před záznamem přístupu); stav neuděleného přístupu se nemění, ať „Teď ne“ neztratí odložení.
 */
final readonly class RevokeAccess implements Action, AlwaysConfirm, ConcernsNoCustomer, CustomerNever
{
    public function __construct(public string $kind) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $userId = AccessGrants::userOf($context);
        $kind = app(AccessKinds::class)->get($this->kind);
        $holder = $kind->holder($userId);
        AccessGrants::lock();
        $state = AccessGrants::state($kind->name(), $holder);
        $kind->forget($context, $holder);
        if ($state['state'] !== AccessGrants::GRANTED) {
            return $state;
        }

        return AccessGrants::write($context, $kind->name(), $holder, AccessGrants::REVOKED);
    }
}

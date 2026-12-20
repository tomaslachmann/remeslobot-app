<?php

namespace App\Domain\AccessGrants\Actions;

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\AccessGrants\Kinds\AccessKinds;
use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;

/**
 * Uživatel přístup odebere (#77): vypínačem v Účtu, nebo parťák za něj hned na jeho výslovný pokyn v rozhovoru (#1634,
 * story #82 UC-4; zakladatel 20. 12. 2026: „Bára sama (Doporučeno)“). Proto `FreeForUser` jako vzor
 * `CancelMistakenAppointment`: kdo jedná za uživatele, provede ji rovnou; zákazník nikdy. Udělení zůstává na potvrzení
 * (`GrantAccess`). Stav
 * `revoked` a modul druhu smaže data, která parťák přístupem dostal. Data se smažou vždy (mohla přijít
 * i před záznamem přístupu); stav neuděleného přístupu se nemění, ať „Teď ne“ neztratí odložení.
 */
final readonly class RevokeAccess implements Action, ConcernsNoCustomer, CustomerNever, FreeForUser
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

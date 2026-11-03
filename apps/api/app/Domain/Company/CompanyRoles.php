<?php

namespace App\Domain\Company;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use LogicException;

/** Ověření práv ve firmě aktivní v kontextu akce. */
final class CompanyRoles
{
    /** @throws Rejection */
    public static function requireOwner(ActionContext $context): void
    {
        // Řemeslník sám nebo parťák za něj; zákazníka odmítne už třída rizika (`CustomerNever`).
        if (! $context->actor->actsForUser() || $context->actor->id === null) {
            throw new LogicException('Nastavení vlastníka vyžaduje uživatelského aktéra.');
        }

        self::requireOwnerRole(Membership::activeFor($context->actor->id)?->role);
    }

    /**
     * Předběžná kontrola role, kterou už ověřil přístup k firmě: odmítne dřív, než se čeká na
     * síť. Rozhodující kontrola zůstává v akci ({@see requireOwner()}).
     *
     * @throws Rejection `owner_required`
     */
    public static function requireOwnerRole(?MembershipRole $role): void
    {
        if ($role !== MembershipRole::Owner) {
            throw new Rejection('owner_required', 'Nastavení smí měnit jen aktivní vlastník firmy.');
        }
    }
}

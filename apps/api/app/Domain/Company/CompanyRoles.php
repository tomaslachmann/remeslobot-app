<?php

namespace App\Domain\Company;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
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

        if (! self::ownerActs($context->actor)) {
            throw self::ownerRequired();
        }
    }

    /**
     * Jedná aktivní vlastník firmy z kontextu, sám nebo přes parťáka, který jedná za něj? Kdokoli
     * jiný (člen, parťák sám za sebe, zákazník, systém) ne. Jediné místo, kde se to z aktéra určuje.
     */
    public static function ownerActs(Actor $actor): bool
    {
        return $actor->actsForUser() && $actor->id !== null && self::isOwner($actor->id);
    }

    /** Je uživatel `$userId` aktivním vlastníkem firmy z kontextu? Člen, bývalý člen ani cizí ID ne. */
    public static function isOwner(string $userId): bool
    {
        return Membership::activeFor($userId)?->role === MembershipRole::Owner;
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
            throw self::ownerRequired();
        }
    }

    private static function ownerRequired(): Rejection
    {
        return new Rejection('owner_required', 'Nastavení smí měnit jen aktivní vlastník firmy.');
    }
}

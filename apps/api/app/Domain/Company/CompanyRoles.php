<?php

namespace App\Domain\Company;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use LogicException;

/** Ověření práv ve firmě aktivní v kontextu akce. */
final class CompanyRoles
{
    public static function requireOwner(ActionContext $context): void
    {
        if ($context->actor->kind !== ActorKind::Tradesman || $context->actor->id === null) {
            throw new LogicException('Nastavení vlastníka vyžaduje uživatelského aktéra.');
        }

        $member = Membership::activeFor($context->actor->id);
        if ($member === null || $member->role !== MembershipRole::Owner) {
            throw new Rejection('owner_required', 'Nastavení smí měnit jen aktivní vlastník firmy.');
        }
    }
}

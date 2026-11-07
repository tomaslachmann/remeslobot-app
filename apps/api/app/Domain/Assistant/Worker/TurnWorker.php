<?php

namespace App\Domain\Assistant\Worker;

use App\Domain\Company\Membership;
use App\Domain\Company\MembershipState;

/**
 * Řemeslník tahu: kdo za firmu dělá termín a o kom parťák se zákazníkem mluví. Je to jediný aktivní
 * člen firmy; ve firmě s víc členy parťák nehádá a odpověď je `null`. Čte ve firmě z
 * `CompanyContext::run()` volajícího.
 *
 * TODO(#596): přiřazený řemeslník, až bude přiřazení člena k zakázce.
 */
final class TurnWorker
{
    public static function userId(): ?string
    {
        /** @var list<string> $workers */
        $workers = Membership::query()->where('state', MembershipState::Active->value)->limit(2)->pluck('user_id')->all();

        return count($workers) === 1 ? $workers[0] : null;
    }
}

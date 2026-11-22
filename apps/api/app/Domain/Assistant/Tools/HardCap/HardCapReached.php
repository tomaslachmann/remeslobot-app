<?php

namespace App\Domain\Assistant\Tools\HardCap;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\ConditionalOffer;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Support\Tenancy\CompanyContext;

/**
 * Je útrata firmy tahu dnes nad tvrdým stropem? Jedno místo pro nástroje myšlení, které by poslaly zprávu
 * zákazníkovi (zakladatel u #196: nad tvrdým stropem myslící tah zákazníkovi nic nepředá). Tutéž kontrolu volá
 * nabídka nástroje ({@see ConditionalOffer::offered()}) i jeho provedení. Port stropu se bere z kontejneru až při
 * volání, nástroje jsou singleton katalogu. Širší úsporný režim z jiného důvodu (`trial_end`, `payment_failed`,
 * `ReducedModeInEffect`) tu záměrně není: hlídá se jen tvrdý strop, stejně jako dosavadní odmítnutí při provedení.
 */
final class HardCapReached
{
    public static function for(AssistantTurn $turn): bool
    {
        return CompanyContext::run($turn->companyId, fn (): SpendingCapState => app(SpendingCap::class)->state($turn->companyId)) === SpendingCapState::Hard;
    }
}

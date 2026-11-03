<?php

namespace App\Domain\Actions\Risk\AlwaysConfirm;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Risk\RiskClass;
use App\Domain\Actions\Risk\RiskDecision;
use Closure;

/**
 * Sleva a změna vlastních pravidel, samostatnosti nebo přístupů parťáka: parťák za uživatele ji
 * jen navrhne, i když má oblast povolenou (zakladatel 3. 11. 2026: „Slevy budou chtit vzdy
 * potvrzeni uzivatele rekl bych“; ke změně pravidel a povolení „Vždy s potvrzením“). Zákazník
 * přes odkaz ani přes text zprávy (parťák, který nejedná za uživatele) ji neprovede vůbec.
 */
final readonly class AlwaysConfirmRisk implements RiskClass
{
    public function name(): string
    {
        return 'always_confirm';
    }

    public function markers(): array
    {
        return [AlwaysConfirm::class];
    }

    public function decide(Actor $actor, Closure $granted): RiskDecision
    {
        if ($actor->actsForCustomer()) {
            return RiskDecision::forbiddenForCustomer($this->name());
        }

        return $actor->kind === ActorKind::Assistant ? RiskDecision::propose($this->name()) : RiskDecision::execute($this->name());
    }
}
